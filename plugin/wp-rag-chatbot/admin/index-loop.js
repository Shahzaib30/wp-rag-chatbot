/**
 * The rules of the settings page's polling: when to go on, wait or stop. Nothing here touches the page.
 * Loaded as a classic script before settings.js (window.WPRAGLoop) and by Node's test runner
 * (module.exports).
 */
( function () {
	'use strict';

	const RETRY_DELAY = 5000;
	const MAX_ERRORS = 10;
	const FOLLOW_LIMIT = 600000;
	const STILL_LIMIT = 120000;

	/**
	 * Decides what follows a call of wprag_index_tick.
	 *
	 * @param {number}      errors Consecutive errors so far.
	 * @param {Object|null} tick   The answer's data, or null when the call failed.
	 * @return {Object} { errors, delay, stalled, stop: null, 'done', 'errors' or 'stalled' }.
	 */
	function afterTick( errors, tick ) {
		let delay = RETRY_DELAY;
		let stalled = false;

		if ( tick === null ) {
			errors++;
		} else {
			const progressed = tick.sent + tick.failed > 0;
			// Everything is sent, but the run stays open: its end has not been confirmed.
			stalled = tick.error === null && ! progressed && tick.run_open && tick.counts.pending === 0;

			if ( stalled || ( tick.error !== null && tick.error !== 'locked' ) ) {
				errors++;
			} else if ( progressed ) {
				errors = 0;
			}
			// A batch that moved nothing, as when all rows wait to be retried, must not be asked for at once.
			if ( tick.error === null && progressed ) {
				delay = 0;
			}
		}

		let stop = null;
		if ( errors >= MAX_ERRORS ) {
			stop = stalled ? 'stalled' : 'errors';
		} else if ( tick && ! tick.run_open && tick.counts.pending === 0 ) {
			stop = 'done';
		}

		return { errors, delay, stalled, stop };
	}

	/**
	 * Limits how long the backend's own indexing is watched.
	 *
	 * @param {number} waiting The backend's waiting count at the start.
	 * @return {Object} { step( { ok, waiting, elapsed } ) }, which tells whether to stop.
	 */
	function createFollow( waiting ) {
		let failures = 0;
		let total = 0;
		let still = 0;
		let last = waiting;

		return {
			step( poll ) {
				total += poll.elapsed;
				still += poll.elapsed;
				failures = poll.ok ? 0 : failures + 1;
				if ( poll.ok && poll.waiting !== last ) {
					last = poll.waiting;
					still = 0;
				}

				return ( poll.ok && poll.waiting <= 0 ) || failures >= MAX_ERRORS || total >= FOLLOW_LIMIT || still >= STILL_LIMIT;
			},
		};
	}

	/**
	 * Resolves once the tab is shown.
	 *
	 * @param {Document} doc The document.
	 * @return {Promise} Resolves at once if it is not hidden.
	 */
	function whenVisible( doc ) {
		return new Promise( ( resolve ) => {
			const check = () => {
				if ( ! doc.hidden ) {
					doc.removeEventListener( 'visibilitychange', check );
					resolve();
				}
			};
			doc.addEventListener( 'visibilitychange', check );
			check();
		} );
	}

	const loop = { RETRY_DELAY, afterTick, createFollow, whenVisible };

	if ( 'undefined' !== typeof window ) {
		window.WPRAGLoop = loop;
	}
	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = loop;
	}
} )();
