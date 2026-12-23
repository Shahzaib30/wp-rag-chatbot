/* Settings page. Each feature has its own init function, listed at the end. */
( function () {
	'use strict';

	const config = window.wpragAdmin;
	const form = document.getElementById( 'wprag-settings-form' );
	if ( ! config || ! form ) {
		return;
	}

	// Calls one of the plugin's AJAX actions and resolves to its JSON answer.
	async function request( action ) {
		const response = await fetch( config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: new URLSearchParams( { action, _ajax_nonce: config.nonce } ),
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

	[ initConnectionTest ].forEach( ( init ) => init() );
} )();
