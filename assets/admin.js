/**
 * Impact Flow Image Optimizer: Optimise images screen and Media Library row actions.
 *
 * Plain ES2017, no build step. Uses wp.apiFetch and wp.i18n.
 */
( function () {
	'use strict';

	var wp = window.wp;
	if ( ! wp || ! wp.apiFetch || ! wp.i18n ) {
		return;
	}

	var apiFetch = wp.apiFetch;
	var __ = wp.i18n.__;
	var _n = wp.i18n._n;
	var sprintf = wp.i18n.sprintf;
	var ROUTE = '/impact-flow-image-optimizer/v1';
	var config = window.ifioAdmin || {};

	var MAX_CONSECUTIVE_ERRORS = 3;
	var PAGE_SIZE = 50;
	var ANNOUNCE_EVERY = 25;
	var ANNOUNCE_MS = 15000;

	function formatNumber( value ) {
		try {
			return new Intl.NumberFormat( document.documentElement.lang || undefined ).format( value );
		} catch ( e ) {
			return String( value );
		}
	}

	function formatBytes( bytes ) {
		var units = [ 'B', 'KB', 'MB', 'GB', 'TB' ];
		var value = Math.max( 0, Number( bytes ) || 0 );
		var unit = 0;
		while ( value >= 1024 && unit < units.length - 1 ) {
			value /= 1024;
			unit++;
		}
		var text;
		try {
			text = new Intl.NumberFormat( document.documentElement.lang || undefined, { maximumFractionDigits: unit ? 1 : 0 } ).format( value );
		} catch ( e ) {
			text = String( Math.round( value * 10 ) / 10 );
		}
		return text + ' ' + units[ unit ];
	}

	function byId( id ) {
		return document.getElementById( id );
	}

	/**
	 * Classify a rejected apiFetch call.
	 *
	 * session: the login or nonce is no longer valid, so nothing will work.
	 * busy: another request is already working on this image.
	 * image: the server answered and refused this one image.
	 * technical: network, server crash or a response that was not JSON.
	 */
	function classify( error ) {
		var code = error && error.code ? String( error.code ) : '';
		var status = error && error.data && error.data.status ? Number( error.data.status ) : 0;
		if ( 'rest_cookie_invalid_nonce' === code || 'rest_forbidden' === code || 'rest_not_logged_in' === code || 401 === status ) {
			return 'session';
		}
		if ( 'ifio_locked' === code ) {
			return 'busy';
		}
		if ( 0 === code.indexOf( 'ifio_' ) ) {
			return 'image';
		}
		return 'technical';
	}

	function errorMessage( error ) {
		if ( error && error.message ) {
			return String( error.message );
		}
		return __( 'The server did not answer as expected.', 'impact-flow-image-optimizer' );
	}

	var SESSION_MESSAGE = __( 'Your session has expired or you no longer have permission. Reload this page and sign in again. Nothing is lost: finished images stay optimised.', 'impact-flow-image-optimizer' );

	/* ------------------------------------------------------------------
	 * Optimise images screen
	 * ---------------------------------------------------------------- */

	function initPage() {
		var el = {
			loading: byId( 'ifio-loading' ),
			error: byId( 'ifio-error' ),
			errorText: byId( 'ifio-error-text' ),
			retryLoad: byId( 'ifio-retry-load' ),
			summary: byId( 'ifio-summary' ),
			summaryHeading: byId( 'ifio-summary-heading' ),
			rows: byId( 'ifio-summary-rows' ),
			controls: byId( 'ifio-controls' ),
			toggle: byId( 'ifio-toggle' ),
			retryFailed: byId( 'ifio-retry-failed' ),
			progress: byId( 'ifio-progress' ),
			bar: byId( 'ifio-bar' ),
			count: byId( 'ifio-count' ),
			saved: byId( 'ifio-saved' ),
			current: byId( 'ifio-current' ),
			result: byId( 'ifio-result' ),
			resultText: byId( 'ifio-result-text' ),
			failures: byId( 'ifio-failures' ),
			failureList: byId( 'ifio-failure-list' ),
			live: byId( 'ifio-live' )
		};

		var selected = Array.isArray( config.ids ) ? config.ids.slice() : [];
		var selectedMode = selected.length > 0;

		var summary = null;
		var loadingSummary = false;

		// Run state. "state" is idle, running, paused, stopped or done.
		var run = {
			state: 'idle',
			pauseRequested: false,
			retryFailed: false,
			cursor: 0,
			buffer: [],
			selectedLeft: [],
			total: 0,
			processed: 0,
			optimised: 0,
			unchanged: 0,
			busy: 0,
			failed: 0,
			savedBytes: 0,
			technicalInRow: 0,
			stopReason: ''
		};
		var announcedAt = 0;

		function show( node, visible ) {
			if ( visible ) {
				node.removeAttribute( 'hidden' );
			} else {
				node.setAttribute( 'hidden', '' );
			}
		}

		function setDisabled( button, disabled ) {
			// aria-disabled keeps keyboard focus on the button.
			if ( disabled ) {
				button.setAttribute( 'aria-disabled', 'true' );
			} else {
				button.removeAttribute( 'aria-disabled' );
			}
		}

		function isDisabled( button ) {
			return 'true' === button.getAttribute( 'aria-disabled' );
		}

		function announce( message, force ) {
			var now = Date.now();
			if ( ! force && now - announcedAt < ANNOUNCE_MS ) {
				return;
			}
			announcedAt = now;
			// Clear first so an identical message is announced again.
			el.live.textContent = '';
			window.setTimeout( function () {
				el.live.textContent = message;
			}, 50 );
		}

		function progressText() {
			return sprintf(
				/* translators: 1: images handled so far, 2: images to handle. */
				__( '%1$s of %2$s', 'impact-flow-image-optimizer' ),
				formatNumber( run.processed ),
				formatNumber( Math.max( run.total, run.processed ) )
			);
		}

		function updateProgress( currentName ) {
			var max = Math.max( run.total, run.processed, 1 );
			el.bar.max = max;
			el.bar.value = run.processed;
			el.count.textContent = progressText();
			el.saved.textContent = sprintf(
				/* translators: %s: saved disk space, for example 12 MB. */
				__( 'Saved so far: %s', 'impact-flow-image-optimizer' ),
				formatBytes( run.savedBytes )
			);
			if ( currentName ) {
				el.current.textContent = sprintf(
					/* translators: %s: file name. */
					__( 'Current file: %s', 'impact-flow-image-optimizer' ),
					currentName
				);
			}
			if ( run.processed > 0 && 0 === run.processed % ANNOUNCE_EVERY ) {
				announce( progressText(), false );
			}
		}

		function toggleLabel() {
			if ( 'running' === run.state ) {
				return run.pauseRequested ? __( 'Pausing after this image…', 'impact-flow-image-optimizer' ) : __( 'Pause', 'impact-flow-image-optimizer' );
			}
			if ( 'paused' === run.state || 'stopped' === run.state ) {
				return __( 'Resume', 'impact-flow-image-optimizer' );
			}
			var count = selectedMode ? selected.length : ( summary ? summary.pending : 0 );
			return sprintf(
				/* translators: %s: number of images. */
				_n( 'Optimise %s image', 'Optimise %s images', count, 'impact-flow-image-optimizer' ),
				formatNumber( count )
			);
		}

		function updateControls() {
			var idle = 'idle' === run.state || 'done' === run.state;
			var count = selectedMode ? selected.length : ( summary ? summary.pending : 0 );
			var canStart = ! idle || count > 0;

			show( el.controls, !! summary );
			el.toggle.textContent = toggleLabel();
			setDisabled( el.toggle, 'running' === run.state && run.pauseRequested );
			show( el.toggle, canStart && 'session' !== run.stopReason );

			var failed = summary ? summary.failed : 0;
			el.retryFailed.textContent = sprintf(
				/* translators: %s: number of images. */
				_n( 'Retry %s failed image', 'Retry %s failed images', failed, 'impact-flow-image-optimizer' ),
				formatNumber( failed )
			);
			show( el.retryFailed, idle && ! selectedMode && failed > 0 );
		}

		function addRow( label, count, detail ) {
			var tr = document.createElement( 'tr' );
			var th = document.createElement( 'th' );
			th.scope = 'row';
			th.textContent = label;
			var tdCount = document.createElement( 'td' );
			tdCount.textContent = formatNumber( count );
			var tdDetail = document.createElement( 'td' );
			tdDetail.textContent = detail;
			tr.appendChild( th );
			tr.appendChild( tdCount );
			tr.appendChild( tdDetail );
			el.rows.appendChild( tr );
		}

		function renderSummary() {
			el.rows.textContent = '';
			addRow(
				__( 'To optimise', 'impact-flow-image-optimizer' ),
				summary.pending,
				summary.pending > 0 ? sprintf(
					/* translators: %s: total file size. */
					__( 'Current size %s', 'impact-flow-image-optimizer' ),
					formatBytes( summary.pending_bytes )
				) : __( 'Nothing waiting', 'impact-flow-image-optimizer' )
			);
			addRow( __( 'Already fine', 'impact-flow-image-optimizer' ), summary.current, __( 'Already in the configured format and size', 'impact-flow-image-optimizer' ) );
			addRow(
				__( 'Optimised here', 'impact-flow-image-optimizer' ),
				summary.optimised,
				summary.optimised > 0 ? sprintf(
					/* translators: %s: total saved disk space. */
					__( 'Saved %s in total', 'impact-flow-image-optimizer' ),
					formatBytes( summary.saved_bytes )
				) : __( 'Nothing yet', 'impact-flow-image-optimizer' )
			);
			addRow( __( 'No saving possible', 'impact-flow-image-optimizer' ), summary.skipped, __( 'Left as they were', 'impact-flow-image-optimizer' ) );
			addRow( __( 'Failed', 'impact-flow-image-optimizer' ), summary.failed, summary.failed > 0 ? __( 'Use Retry failed after fixing the cause', 'impact-flow-image-optimizer' ) : '' );
			addRow( __( 'Not supported', 'impact-flow-image-optimizer' ), summary.unsupported, __( 'Formats or files this server cannot convert', 'impact-flow-image-optimizer' ) );
			if ( summary.processing > 0 ) {
				addRow( __( 'In progress', 'impact-flow-image-optimizer' ), summary.processing, __( 'Being processed, or interrupted earlier', 'impact-flow-image-optimizer' ) );
			}

			show( el.summary, true );
			updateControls();
		}

		function loadSummary() {
			if ( loadingSummary ) {
				return Promise.resolve();
			}
			loadingSummary = true;
			show( el.error, false );
			show( el.loading, true );
			return apiFetch( { path: ROUTE + '/summary' } ).then( function ( data ) {
				summary = data;
				show( el.loading, false );
				renderSummary();
			} ).catch( function ( error ) {
				show( el.loading, false );
				el.errorText.textContent = 'session' === classify( error ) ? SESSION_MESSAGE : sprintf(
					/* translators: %s: error message. */
					__( 'The summary could not be loaded: %s', 'impact-flow-image-optimizer' ),
					errorMessage( error )
				);
				show( el.error, true );
			} ).then( function () {
				loadingSummary = false;
			} );
		}

		function addFailure( id, name, reason ) {
			run.failed++;
			show( el.failures, true );
			var li = document.createElement( 'li' );
			var strong = document.createElement( 'strong' );
			strong.textContent = sprintf(
				/* translators: %s: image file name. */
				__( 'Failed: %s', 'impact-flow-image-optimizer' ),
				name || sprintf(
					/* translators: %d: attachment ID. */
					__( 'Image %d', 'impact-flow-image-optimizer' ),
					id
				)
			);
			li.appendChild( strong );
			li.appendChild( document.createTextNode( ' ' + reason + ' ' ) );
			var link = document.createElement( 'a' );
			link.href = ( config.editUrl || '' ) + id;
			link.textContent = __( 'Open in Media Library', 'impact-flow-image-optimizer' );
			li.appendChild( link );
			el.failureList.appendChild( li );
		}

		function onBeforeUnload( event ) {
			if ( 'running' === run.state ) {
				event.preventDefault();
				event.returnValue = '';
				return '';
			}
			return undefined;
		}

		function nextBatch() {
			if ( selectedMode ) {
				var batch = run.selectedLeft.splice( 0, PAGE_SIZE );
				return Promise.resolve( batch.map( function ( id ) {
					return { id: id, filename: ( config.names && config.names[ id ] ) || '' };
				} ) );
			}
			var query = '?after=' + run.cursor + '&limit=' + PAGE_SIZE + ( run.retryFailed ? '&retry_failed=1' : '' );
			return apiFetch( { path: ROUTE + '/queue' + query } ).then( function ( data ) {
				var items = data && Array.isArray( data.items ) ? data.items : [];
				if ( items.length ) {
					run.cursor = items[ items.length - 1 ].id;
				}
				return items;
			} );
		}

		function handleResult( item, result ) {
			run.processed++;
			if ( 'failed' === result.state || 'unsupported' === result.state ) {
				if ( 'failed' === result.state ) {
					addFailure( item.id, result.filename || item.filename, result.message || __( 'Optimising failed.', 'impact-flow-image-optimizer' ) );
				} else {
					run.unchanged++;
				}
			} else if ( 'optimised' === result.state && false !== result.changed ) {
				run.optimised++;
				run.savedBytes += Number( result.saved ) || 0;
			} else {
				run.unchanged++;
			}
			updateProgress( result.filename || item.filename );
		}

		function stop( reason, message ) {
			run.state = 'stopped';
			run.stopReason = reason;
			el.resultText.textContent = message;
			show( el.result, true );
			announce( message, true );
		}

		async function processItem( item ) {
			el.current.textContent = sprintf(
				/* translators: %s: file name or image number. */
				__( 'Current file: %s', 'impact-flow-image-optimizer' ),
				item.filename || sprintf( __( 'Image %d', 'impact-flow-image-optimizer' ), item.id )
			);
			try {
				var result = await apiFetch( {
					path: ROUTE + '/images/' + item.id + '/optimise',
					method: 'POST',
					data: { force: false }
				} );
				run.technicalInRow = 0;
				handleResult( item, result );
				return true;
			} catch ( error ) {
				var kind = classify( error );
				if ( 'session' === kind ) {
					stop( 'session', SESSION_MESSAGE );
					return false;
				}
				run.processed++;
				if ( 'busy' === kind ) {
					run.busy++;
					run.technicalInRow = 0;
					updateProgress( item.filename );
					return true;
				}
				addFailure( item.id, item.filename, errorMessage( error ) );
				if ( 'technical' === kind ) {
					run.technicalInRow++;
					if ( run.technicalInRow >= MAX_CONSECUTIVE_ERRORS ) {
						stop( 'technical', sprintf(
							/* translators: %d: number of failed requests in a row. */
							__( 'Stopped after %d failed requests in a row. Check the connection or the server logs, then choose Resume.', 'impact-flow-image-optimizer' ),
							MAX_CONSECUTIVE_ERRORS
						) );
						updateProgress( item.filename );
						return false;
					}
				} else {
					run.technicalInRow = 0;
				}
				updateProgress( item.filename );
				return true;
			}
		}

		async function loop() {
			run.state = 'running';
			run.pauseRequested = false;
			run.technicalInRow = 0;
			show( el.result, false );
			show( el.progress, true );
			updateControls();
			announce( __( 'Optimising started.', 'impact-flow-image-optimizer' ), true );
			window.addEventListener( 'beforeunload', onBeforeUnload );

			var finished = false;
			try {
				while ( 'running' === run.state ) {
					if ( run.pauseRequested ) {
						run.state = 'paused';
						break;
					}
					if ( ! run.buffer.length ) {
						var batch;
						try {
							batch = await nextBatch();
						} catch ( error ) {
							if ( 'session' === classify( error ) ) {
								stop( 'session', SESSION_MESSAGE );
							} else {
								stop( 'technical', sprintf(
									/* translators: %s: error message. */
									__( 'The list of images could not be loaded: %s. Choose Resume to try again.', 'impact-flow-image-optimizer' ),
									errorMessage( error )
								) );
							}
							break;
						}
						if ( ! batch.length ) {
							finished = true;
							break;
						}
						run.buffer = batch;
					}
					var item = run.buffer.shift();
					var ok = await processItem( item );
					if ( ! ok ) {
						// The item that stopped the run on a session error is not counted; retry it on resume.
						if ( 'session' === run.stopReason ) {
							run.buffer.unshift( item );
						}
						break;
					}
				}
			} finally {
				window.removeEventListener( 'beforeunload', onBeforeUnload );
			}

			if ( finished ) {
				finish();
			} else if ( 'paused' === run.state ) {
				updateControls();
				announce( sprintf(
					/* translators: %s: progress such as "12 of 277". */
					__( 'Paused. %s.', 'impact-flow-image-optimizer' ),
					progressText()
				), true );
				el.toggle.focus();
			} else {
				updateControls();
				el.toggle.focus();
			}
		}

		function finish() {
			run.state = 'done';
			var message = sprintf(
				/* translators: 1: optimised, 2: unchanged, 3: failed, 4: saved space. */
				__( 'Finished. %1$s optimised, %2$s left as they were, %3$s failed. Saved %4$s.', 'impact-flow-image-optimizer' ),
				formatNumber( run.optimised ),
				formatNumber( run.unchanged + run.busy ),
				formatNumber( run.failed ),
				formatBytes( run.savedBytes )
			);
			if ( run.busy > 0 ) {
				message += ' ' + sprintf(
					/* translators: %s: number of images. */
					_n( '%s image was busy and was skipped; run again to include it.', '%s images were busy and were skipped; run again to include them.', run.busy, 'impact-flow-image-optimizer' ),
					formatNumber( run.busy )
				);
			}
			el.resultText.textContent = message;
			show( el.result, true );
			announce( message, true );
			if ( selectedMode ) {
				// Stay in selection mode with nothing left, so the main button does not
				// turn into "optimise the whole library" under the pointer.
				selected = [];
			}
			loadSummary().then( function () {
				updateControls();
				el.result.focus();
			} );
		}

		function resetRun( retryFailed ) {
			run.pauseRequested = false;
			run.retryFailed = retryFailed;
			run.cursor = 0;
			run.buffer = [];
			run.selectedLeft = selected.slice();
			run.processed = 0;
			run.optimised = 0;
			run.unchanged = 0;
			run.busy = 0;
			run.failed = 0;
			run.savedBytes = 0;
			run.technicalInRow = 0;
			run.stopReason = '';
			el.failureList.textContent = '';
			show( el.failures, false );
			if ( selectedMode ) {
				run.total = selected.length;
			} else {
				run.total = summary ? summary.pending + ( retryFailed ? summary.failed : 0 ) : 0;
			}
			updateProgress( '' );
		}

		el.toggle.addEventListener( 'click', function () {
			if ( isDisabled( el.toggle ) ) {
				return;
			}
			if ( 'running' === run.state ) {
				run.pauseRequested = true;
				updateControls();
				return;
			}
			if ( 'paused' === run.state || 'stopped' === run.state ) {
				loop();
				return;
			}
			if ( ! summary ) {
				return;
			}
			resetRun( false );
			loop();
		} );

		el.retryFailed.addEventListener( 'click', function () {
			if ( 'running' === run.state || ! summary || summary.failed < 1 ) {
				return;
			}
			resetRun( true );
			loop();
		} );

		el.retryLoad.addEventListener( 'click', function () {
			loadSummary();
		} );

		updateControls();
		loadSummary();
	}

	/* ------------------------------------------------------------------
	 * Media Library list: row actions
	 * ---------------------------------------------------------------- */

	function initRows() {
		var busy = {};

		function findRow( button ) {
			return button.closest( 'tr' );
		}

		function update( row, button, result, message ) {
			var slot = button.closest( '.ifio-slot' );
			var format = row.querySelector( '.ifio-format' );
			var state = row.querySelector( '.ifio-state' );
			if ( result ) {
				if ( format ) {
					format.textContent = result.format;
				}
				if ( state ) {
					state.textContent = result.health || result.message;
				}
			} else if ( state ) {
				state.textContent = message;
			}
			if ( ! slot ) {
				return;
			}
			var optimise = slot.querySelector( '[data-ifio-action="optimise"]' );
			var restore = slot.querySelector( '[data-ifio-action="restore"]' );
			var out = slot.querySelector( '.ifio-slot-result' );
			if ( result ) {
				var canOptimise = 'pending' === result.state || 'failed' === result.state;
				optimise.hidden = ! canOptimise;
				restore.hidden = ! result.can_restore;
			}
			out.textContent = message;
		}

		function run( button, action ) {
			var id = button.getAttribute( 'data-id' );
			if ( busy[ id ] ) {
				return;
			}
			var row = findRow( button );
			if ( ! row ) {
				return;
			}
			if ( 'restore' === action && ! window.confirm( __( 'Restore the original of this image? The optimised files will no longer be used.', 'impact-flow-image-optimizer' ) ) ) {
				return;
			}
			busy[ id ] = true;
			button.setAttribute( 'aria-disabled', 'true' );
			var actions = button.closest( '.row-actions' );
			if ( actions ) {
				actions.classList.add( 'visible' );
			}
			var working = 'restore' === action ? __( 'Restoring…', 'impact-flow-image-optimizer' ) : __( 'Optimising…', 'impact-flow-image-optimizer' );
			var state = row.querySelector( '.ifio-state' );
			if ( state ) {
				state.textContent = working;
			}
			var out = button.closest( '.ifio-slot' ).querySelector( '.ifio-slot-result' );
			out.textContent = working;

			apiFetch( { path: ROUTE + '/images/' + id + '/' + action, method: 'POST', data: {} } ).then( function ( result ) {
				update( row, button, result, result.message || result.health );
			} ).catch( function ( error ) {
				var kind = classify( error );
				update( row, button, null, 'session' === kind ? SESSION_MESSAGE : errorMessage( error ) );
			} ).then( function () {
				busy[ id ] = false;
				button.removeAttribute( 'aria-disabled' );
				if ( button.hidden ) {
					var slot = button.closest( '.ifio-slot' );
					var next = slot.querySelector( '.ifio-row-action:not([hidden])' ) || slot.querySelector( '.ifio-slot-result' );
					next.focus();
				}
			} );
		}

		document.addEventListener( 'click', function ( event ) {
			var button = event.target && event.target.closest ? event.target.closest( '.ifio-row-action' ) : null;
			if ( ! button || 'true' === button.getAttribute( 'aria-disabled' ) ) {
				return;
			}
			event.preventDefault();
			run( button, button.getAttribute( 'data-ifio-action' ) );
		} );
	}

	function ready( callback ) {
		if ( 'loading' === document.readyState ) {
			document.addEventListener( 'DOMContentLoaded', callback );
		} else {
			callback();
		}
	}

	ready( function () {
		if ( byId( 'ifio-app' ) ) {
			initPage();
		} else {
			initRows();
		}
	} );
}() );
