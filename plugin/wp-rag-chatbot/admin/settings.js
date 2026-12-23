/* Settings page. Each feature has its own init function, listed at the end. */
( function () {
	'use strict';

	const config = window.wpragAdmin;
	const form = document.getElementById( 'wprag-settings-form' );
	if ( ! config || ! form ) {
		return;
	}

	const RETRY_DELAY = 5000;
	const MAX_ERRORS = 10;

	// Calls one of the plugin's AJAX actions and resolves to its JSON answer.
	async function request( action, data = {} ) {
		const response = await fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams( { ...data, action, _ajax_nonce: config.nonce } ),
		} );

		return response.json();
	}

	function initConnectionTest() {
		const button = document.getElementById( 'wprag-test-connection' );
		const unsaved = document.getElementById( 'wprag-unsaved' );
		const output = document.getElementById( 'wprag-test-result' );
		const snapshot = () => new URLSearchParams( new FormData( form ) ).toString();
		const saved = snapshot();
		let busy = false;

		// The test uses the saved settings, so it waits until the form matches them.
		function update() {
			const dirty = snapshot() !== saved;
			unsaved.hidden = ! dirty;
			button.disabled = busy || dirty;
			if ( dirty ) {
				output.textContent = '';
			}
		}

		button.addEventListener( 'click', async () => {
			busy = true;
			update();
			output.className = '';
			output.textContent = config.i18n.testing;

			let ok = false;
			let text = config.i18n.failed;
			try {
				const result = await request( 'wprag_test_connection' );
				ok = result.ok === true;
				text = ok ? config.i18n.connected.replace( '%s', () => result.site ) : result.message || text;
			} catch {
				// Not JSON, or no answer: the general text stands.
			}

			output.className = ok ? 'wprag-ok' : 'wprag-error';
			output.textContent = text;
			busy = false;
			update();
		} );

		form.addEventListener( 'input', update );
		form.addEventListener( 'change', update );
		update();
	}

	// Puts the values into a text's %s, or %1$s and so on.
	function format( text, ...values ) {
		let next = 0;

		return text.replace( /%(?:(\d+)\$)?s/g, ( match, position ) => String( values[ position ? position - 1 : next++ ] ) );
	}

	function initIndex() {
		const panel = document.getElementById( 'wprag-index' );
		const configured = panel.dataset.configured === '1';
		const byId = ( name ) => document.getElementById( 'wprag-index-' + name );
		const start = byId( 'start' );
		const message = byId( 'message' );
		const retryAll = byId( 'retry-all' );
		const failures = byId( 'failures' );
		const lastError = byId( 'last-error' );
		let runOpen = false;
		let pending = 0;
		let waiting = 0;
		let running = false;
		let following = false;

		const sleep = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

		function visible() {
			return new Promise( ( resolve ) => {
				const check = () => {
					if ( ! document.hidden ) {
						document.removeEventListener( 'visibilitychange', check );
						resolve();
					}
				};
				document.addEventListener( 'visibilitychange', check );
				check();
			} );
		}

		// Resolves to the data of a successful answer. Otherwise it throws the server's text, or a general one.
		async function call( action, data ) {
			let result;
			try {
				result = await request( action, data );
			} catch {
				// Not JSON, or no answer.
			}
			if ( ! result || ! result.success ) {
				throw new Error( result?.data?.message || config.i18n.requestFailed );
			}

			return result.data;
		}

		function showCounts( counts ) {
			pending = counts.pending;
			const total = counts.sent + counts.pending + counts.failed;
			byId( 'progress' ).textContent = total ? format( config.i18n.progress, counts.sent, total ) : '';
			byId( 'local' ).textContent = format( config.i18n.local, counts.pending, counts.failed );
			byId( 'stuck' ).hidden = ! counts.stuck_deletes;
		}

		// Titles and reasons come from posts and from the backend: they are only ever set as text.
		function row( failure ) {
			const line = document.createElement( 'tr' );
			const cells = [ 0, 1, 2 ].map( () => line.appendChild( document.createElement( 'td' ) ) );

			if ( /^https?:\/\//i.test( failure.link ) ) {
				const link = cells[ 0 ].appendChild( document.createElement( 'a' ) );
				link.href = failure.link;
				link.textContent = failure.title;
			} else {
				cells[ 0 ].textContent = failure.title;
			}
			cells[ 1 ].textContent = failure.reason;

			if ( failure.retry ) {
				const button = cells[ 2 ].appendChild( document.createElement( 'button' ) );
				button.type = 'button';
				button.className = 'button';
				button.textContent = config.i18n.retry;
				button.addEventListener( 'click', () => retry( button, { post_id: failure.post_id } ) );
			}

			return line;
		}

		function show( status ) {
			runOpen = status.run_open;
			showCounts( status.counts );

			const backend = status.backend;
			waiting = backend.error ? 0 : backend.waiting;
			byId( 'backend' ).textContent = backend.error
				? status.backend_message
				: format( config.i18n.backend, backend.indexed, backend.waiting, backend.failed );
			byId( 'sync' ).textContent = backend.error ? '' : format( config.i18n.lastSync, backend.last_sync || config.i18n.never );

			lastError.hidden = ! status.last_error;
			lastError.querySelector( 'p' ).textContent = status.last_error ? status.last_error.message : '';

			failures.hidden = ! status.failures.length;
			failures.querySelector( 'tbody' ).replaceChildren( ...status.failures.map( row ) );
		}

		async function refresh() {
			try {
				show( await call( 'wprag_index_status' ) );
			} catch ( error ) {
				message.textContent = error.message;
			}
		}

		const hasWork = () => configured && ( pending > 0 || runOpen );

		// Sends batch after batch while there is work. Only one loop runs at a time.
		async function run() {
			if ( running ) {
				return;
			}
			running = true;

			let errors = 0;
			let refreshed = Date.now();
			while ( hasWork() ) {
				await visible();

				let pause = true;
				try {
					const result = await call( 'wprag_index_tick' );
					runOpen = result.run_open;
					showCounts( result.counts );

					// A batch that moved nothing, as when all rows wait to be retried, must not be asked for at once.
					const progressed = result.sent + result.failed > 0;
					pause = result.error !== null || ! progressed;
					message.textContent = result.message;
					if ( result.error !== null && result.error !== 'locked' ) {
						errors++;
					} else if ( progressed ) {
						errors = 0;
					}
				} catch ( error ) {
					message.textContent = error.message;
					errors++;
				}

				if ( errors >= MAX_ERRORS ) {
					message.textContent = config.i18n.stopped;
					break;
				}
				if ( ! hasWork() ) {
					break;
				}
				if ( Date.now() - refreshed >= RETRY_DELAY * 2 ) {
					await refresh();
					refreshed = Date.now();
				}
				if ( pause ) {
					await sleep( RETRY_DELAY );
				}
			}

			running = false;
			await refresh();
			follow();
		}

		// The backend indexes what it took on its own time; follow it until it is done.
		async function follow() {
			if ( following ) {
				return;
			}
			following = true;
			while ( ! running && waiting > 0 ) {
				await sleep( RETRY_DELAY );
				await visible();
				await refresh();
			}
			following = false;
		}

		async function retry( button, data ) {
			button.disabled = true;
			try {
				await call( 'wprag_index_retry', data );
				await refresh();
				run();
			} catch ( error ) {
				message.textContent = error.message;
			}
			button.disabled = false;
		}

		start.addEventListener( 'click', async () => {
			// eslint-disable-next-line no-alert
			if ( runOpen && ! window.confirm( config.i18n.confirmRestart ) ) {
				return;
			}
			start.disabled = true;
			message.textContent = '';
			byId( 'progress' ).textContent = config.i18n.starting;
			try {
				const result = await call( 'wprag_index_start' );
				byId( 'progress' ).textContent = format( config.i18n.queued, result.queued );
				await refresh();
				run();
			} catch ( error ) {
				byId( 'progress' ).textContent = '';
				message.textContent = error.message;
			}
			start.disabled = false;
		} );

		retryAll.addEventListener( 'click', () => retry( retryAll, {} ) );

		byId( 'dismiss' ).addEventListener( 'click', async () => {
			try {
				await call( 'wprag_index_dismiss' );
				lastError.hidden = true;
			} catch ( error ) {
				message.textContent = error.message;
			}
		} );

		refresh().then( run );
	}

	[ initConnectionTest, initIndex ].forEach( ( init ) => init() );
} )();
