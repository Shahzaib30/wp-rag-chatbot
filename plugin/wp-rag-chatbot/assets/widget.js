/**
 * The chat widget's interface. It makes no request until the visitor opens the chat.
 *
 * Everything shown is built with createElement and textContent. Answers and source
 * titles are written by a model from page content, and stored messages can be edited,
 * so no text may ever be parsed as markup.
 */
( function () {
	'use strict';

	const core = window.WPRAGCore;
	const config = window.wpragConfig;
	if ( ! core || ! config || ! config.strings || document.getElementById( 'wprag-root' ) ) {
		return;
	}

	const strings = config.strings;
	const color = /^#[0-9a-f]{6}$/i.test( config.color ) ? config.color : '#1f6feb';
	const onColor = core.readableTextColor( color );
	const corner = 'left' === config.position ? 'left' : 'right';

	const MAX_MESSAGE_CHARS = 1000;
	const CSS_WAIT_MS = 1500;
	const ANNOUNCE_EVERY_MS = 1000;
	const WORDPRESS_WAIT_MS = 10000;
	const CHAT_WAIT_MS = 20000;
	// The backend sends a heartbeat after every 15 seconds of silence.
	const SILENCE_MS = 45000;
	const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;

	const store = core.createStore( sessionStorageOrNull(), 'wprag_chat:' + config.restUrl );
	const phone = window.matchMedia( '(max-width: 480px)' );

	// The conversation: { cid, messages, answered, lead }, as WPRAGCore.createStore keeps it.
	let state = null;
	// The elements, set when the panel is first built.
	let ui = null;
	let isOpen = false;
	// Whether the stylesheet has arrived.
	let isStyled = false;
	// Kept in memory only.
	let nonce = null;
	let sessionRequest = null;
	// The answer in progress: { message, view, controller, announced, announcedAt, frame, finished }.
	let current = null;
	let waitUntil = 0;

	const host = document.createElement( 'div' );
	host.id = 'wprag-root';
	// Themes style bare divs, and some hide empty ones, so these win over any rule.
	[
		[ 'all', 'initial' ],
		[ 'display', 'block' ],
		[ 'position', 'fixed' ],
		[ 'bottom', '0' ],
		[ corner, '0' ],
		[ 'width', '0' ],
		[ 'height', '0' ],
		[ 'z-index', '2147483000' ],
	].forEach( ( [ name, value ] ) => host.style.setProperty( name, value, 'important' ) );
	const shadow = host.attachShadow( { mode: 'open' } );
	const launcher = buildLauncher();
	shadow.append( buildFirstStyles(), launcher );
	document.body.append( host );

	/* Building */

	// Reading window.sessionStorage throws when storage is blocked. The store copes with null.
	function sessionStorageOrNull() {
		try {
			return window.sessionStorage;
		} catch ( error ) {
			return null;
		}
	}

	function el( tag, className, text ) {
		const element = document.createElement( tag );
		if ( className ) {
			element.className = className;
		}
		if ( undefined !== text ) {
			element.textContent = text;
		}
		return element;
	}

	function button( className, name ) {
		const element = el( 'button', className );
		element.type = 'button';
		if ( name ) {
			element.setAttribute( 'aria-label', name );
		}
		return element;
	}

	function icon( path ) {
		const namespace = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS( namespace, 'svg' );
		const shape = document.createElementNS( namespace, 'path' );
		Object.entries( { viewBox: '0 0 24 24', width: '24', height: '24', 'aria-hidden': 'true', focusable: 'false' } ).forEach( ( [ name, value ] ) => svg.setAttribute( name, value ) );
		Object.entries( { d: path, fill: 'none', stroke: 'currentColor', 'stroke-width': '2', 'stroke-linecap': 'round', 'stroke-linejoin': 'round' } ).forEach( ( [ name, value ] ) => shape.setAttribute( name, value ) );
		svg.append( shape );
		return svg;
	}

	function fill( template, value ) {
		return String( template ).split( '%s' ).join( value );
	}

	// Styled here because the stylesheet is only fetched when the chat is opened.
	// The browser's own focus ring is left alone.
	function buildLauncher() {
		const element = button( 'launcher', strings.launcher );
		Object.assign( element.style, {
			position: 'fixed',
			bottom: 'calc(20px + env(safe-area-inset-bottom, 0px))',
			[ corner ]: 'calc(20px + env(safe-area-inset-' + corner + ', 0px))',
			display: 'flex',
			alignItems: 'center',
			justifyContent: 'center',
			boxSizing: 'border-box',
			width: '56px',
			height: '56px',
			margin: '0',
			padding: '0',
			border: '1px solid rgba(127, 127, 127, 0.5)',
			borderRadius: '50%',
			background: color,
			color: onColor,
			boxShadow: '0 4px 14px rgba(0, 0, 0, 0.25)',
			cursor: 'pointer',
		} );
		element.setAttribute( 'aria-haspopup', 'dialog' );
		element.setAttribute( 'aria-expanded', 'false' );
		element.append( icon( 'M21 12a8 8 0 0 1-8 8H4l2-3.5A8 8 0 1 1 21 12z' ) );
		element.addEventListener( 'click', open );
		return element;
	}

	// The rules that cannot be set on an element, and that are needed before the stylesheet.
	// The ring has two tones, as the page behind it can have any colour.
	function buildFirstStyles() {
		return el(
			'style',
			'',
			'.launcher:focus-visible { outline: 3px solid #1c1e21 !important; outline-offset: 3px !important; box-shadow: 0 0 0 3px #ffffff !important; }' +
			'@media print { :host { display: none !important; } }'
		);
	}

	// What keeps the panel usable while the stylesheet is missing. Inline styles would
	// win over the stylesheet, so they are taken away once it is there.
	function applyEssentials( { panel, header, log, announcer, form, input } ) {
		const essentials = [
			[ panel, {
				position: 'fixed',
				bottom: '20px',
				[ corner ]: '20px',
				'flex-direction': 'column',
				'box-sizing': 'border-box',
				width: '380px',
				'max-width': 'calc(100vw - 40px)',
				height: '600px',
				'max-height': 'calc(100vh - 40px)',
				overflow: 'hidden',
				border: '1px solid #7d848d',
				background: '#ffffff',
				color: '#1c1e21',
				'color-scheme': 'light',
				font: '16px/1.5 system-ui, sans-serif',
			} ],
			[ header, { display: 'flex', padding: '0 12px', 'align-items': 'center', 'justify-content': 'space-between' } ],
			[ log, { position: 'relative', flex: '1', 'min-height': '0', 'overflow-y': 'auto', padding: '12px', 'overflow-wrap': 'anywhere' } ],
			[ announcer, { position: 'absolute', width: '1px', height: '1px', overflow: 'hidden', 'clip-path': 'inset(50%)' } ],
			[ form, { display: 'flex', padding: '12px', gap: '8px' } ],
			[ input, { flex: '1', 'min-width': '0', font: 'inherit' } ],
		];
		essentials.forEach( ( [ element, styles ] ) => Object.entries( styles ).forEach( ( [ name, value ] ) => element.style.setProperty( name, value ) ) );
		return () => essentials.forEach( ( [ element, styles ] ) => Object.keys( styles ).forEach( ( name ) => element.style.removeProperty( name ) ) );
	}

	function buildPanel() {
		const title = fill( strings.heading, config.title );
		const panel = el( 'div', 'panel' );
		panel.classList.add( corner );
		panel.hidden = true;
		panel.dir = config.isRtl ? 'rtl' : 'ltr';
		panel.setAttribute( 'role', 'dialog' );
		panel.setAttribute( 'aria-label', title );
		panel.style.setProperty( '--wprag-color', color );
		panel.style.setProperty( '--wprag-on-color', onColor );

		const header = el( 'div', 'header' );
		const heading = el( 'h2', 'heading', title );
		heading.dir = 'auto';
		const closeButton = button( 'close', strings.close );
		closeButton.append( icon( 'M6 6l12 12M18 6L6 18' ) );
		closeButton.addEventListener( 'click', close );
		header.append( heading, closeButton );

		const log = el( 'div', 'log' );
		log.tabIndex = 0;
		log.setAttribute( 'role', 'log' );
		log.setAttribute( 'aria-live', 'polite' );
		log.setAttribute( 'aria-label', strings.conversation );
		const list = el( 'div', 'list' );
		const announcer = el( 'div', 'visually-hidden' );
		log.append( list, announcer );

		// Says once how long to wait after too many messages.
		const notice = el( 'p', 'notice' );
		notice.setAttribute( 'role', 'status' );

		const form = el( 'div', 'composer' );
		const input = el( 'textarea', 'input' );
		input.rows = 1;
		input.maxLength = MAX_MESSAGE_CHARS;
		input.placeholder = strings.placeholder;
		input.dir = 'auto';
		input.setAttribute( 'aria-label', strings.input_label );
		input.addEventListener( 'input', updateControls );
		input.addEventListener( 'keydown', onInputKey );
		const send = button( 'send', strings.send );
		send.append( icon( 'M12 19V5M5 12l7-7 7 7' ) );
		send.addEventListener( 'click', submit );
		const stopButton = button( 'send', strings.stop );
		stopButton.append( icon( 'M7 7h10v10H7z' ) );
		stopButton.addEventListener( 'click', ( event ) => {
			// The second click of a double click on Send lands here.
			if ( event.detail < 2 ) {
				stop();
			}
		} );
		form.append( input, send, stopButton );

		panel.append( header, log, notice, form );
		const footer = buildFooter();
		if ( footer ) {
			panel.append( footer );
		}

		panel.addEventListener( 'keydown', onPanelKey );
		// The page sees these as keys pressed on a div, and would run its shortcuts while the visitor types.
		[ 'keydown', 'keypress', 'keyup' ].forEach( ( type ) => panel.addEventListener( type, ( event ) => event.stopPropagation() ) );

		return { panel, header, log, list, announcer, notice, form, input, send, stopButton };
	}

	function buildFooter() {
		const url = core.safeUrl( config.privacyUrl );
		if ( ! config.privacyText && ! url ) {
			return null;
		}
		const footer = el( 'p', 'footer' );
		if ( config.privacyText ) {
			footer.append( el( 'span', '', config.privacyText ), ' ' );
		}
		if ( url ) {
			footer.append( link( url, strings.privacy, 'noopener noreferrer' ) );
		}
		return footer;
	}

	function link( url, text, rel ) {
		const anchor = el( 'a', '', text );
		anchor.href = url;
		anchor.target = '_blank';
		anchor.rel = rel;
		anchor.append( el( 'span', 'visually-hidden', ' ' + strings.new_tab ) );
		return anchor;
	}

	/* Opening and closing */

	function open() {
		if ( isOpen ) {
			return;
		}
		isOpen = true;
		// If this fails, sending asks again and reports what went wrong.
		getSession().catch( () => {} );

		if ( ui ) {
			show();
			return;
		}

		ui = buildPanel();
		restore();
		updateModal();
		phone.addEventListener( 'change', updateModal );

		// Shown once styled, or after a while with the essentials only.
		const removeEssentials = applyEssentials( ui );
		const styles = el( 'link' );
		let shown = false;
		const showOnce = () => {
			if ( ! shown ) {
				shown = true;
				show();
			}
		};
		styles.addEventListener( 'load', () => {
			// An error page can count as loaded. Only the real stylesheet sets this.
			if ( '' !== window.getComputedStyle( ui.panel ).getPropertyValue( '--bg' ).trim() ) {
				isStyled = true;
				removeEssentials();
				if ( shown ) {
					// Late: the sizes were taken without it.
					setPanelVisible( isOpen );
					resizeInput();
					scrollToEnd();
				}
			}
			showOnce();
		} );
		styles.addEventListener( 'error', showOnce );
		window.setTimeout( showOnce, CSS_WAIT_MS );
		styles.rel = 'stylesheet';
		styles.href = config.cssUrl;
		shadow.append( styles, ui.panel );
	}

	function setPanelVisible( visible ) {
		ui.panel.hidden = ! visible;
		// Set only while visible, as an inline display would undo the hidden attribute.
		ui.panel.style.display = visible && ! isStyled ? 'flex' : '';
	}

	function show() {
		setPanelVisible( true );
		launcher.style.display = 'none';
		launcher.setAttribute( 'aria-expanded', 'true' );
		resizeInput();
		scrollToEnd();
		ui.input.focus();
	}

	// An answer in progress goes on, and is there when the chat is opened again.
	function close() {
		isOpen = false;
		setPanelVisible( false );
		launcher.style.display = 'flex';
		launcher.setAttribute( 'aria-expanded', 'false' );
		launcher.focus();
	}

	// Only a panel that covers the page is modal.
	function updateModal() {
		ui.panel.setAttribute( 'aria-modal', phone.matches ? 'true' : 'false' );
	}

	function onPanelKey( event ) {
		if ( event.isComposing ) {
			return;
		}
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
		} else if ( 'Tab' === event.key && ! event.altKey && ! event.ctrlKey && ! event.metaKey ) {
			event.preventDefault();
			moveFocus( event.shiftKey );
		}
	}

	// Moves focus itself at every step, not only at the ends, because Safari's Tab key
	// skips links and buttons and would leave the panel.
	function moveFocus( backwards ) {
		const stops = Array.from( ui.panel.querySelectorAll( 'button:not(:disabled), a[href], textarea, [tabindex="0"]' ) )
			.filter( ( element ) => element.getClientRects().length );
		if ( backwards ) {
			stops.reverse();
		}
		const active = shadow.activeElement;
		const side = backwards ? Node.DOCUMENT_POSITION_PRECEDING : Node.DOCUMENT_POSITION_FOLLOWING;
		const next = active && stops.find( ( element ) => element !== active && active.compareDocumentPosition( element ) & side );
		( next || stops[ 0 ] ).focus();
	}

	/* Messages */

	function restore() {
		state = store.load();
		if ( config.greeting ) {
			addView( { role: 'assistant', text: config.greeting, sources: [] } );
		}
		state.messages.forEach( ( message ) => {
			// The page was left before this answer ended.
			if ( 'streaming' === message.status ) {
				message.status = 'error';
				message.code = 'stream_ended';
			}
			addView( message );
		} );
		updateControls();
	}

	// A message's elements. The body is not announced, as it changes on every frame: the
	// announcer reads answers out instead. What goes into extra is announced by the log.
	function addView( message ) {
		const isUser = 'user' === message.role;
		const root = el( 'div', isUser ? 'message user' : 'message assistant' );
		const body = el( 'div', 'body' );
		body.setAttribute( 'aria-live', 'off' );
		const extra = el( 'div', 'extra' );
		root.append( el( 'span', 'visually-hidden', isUser ? strings.you : strings.assistant ), body, extra );
		const view = { message, body, extra, targets: new Map() };

		if ( isUser ) {
			const text = el( 'p', '', message.text );
			text.dir = 'auto';
			body.append( text );
		} else {
			renderAnswer( view );
		}
		ui.list.append( root );
		return view;
	}

	function renderAnswer( view ) {
		const { message } = view;
		const streaming = 'streaming' === message.status;
		const sources = streaming ? [] : core.cleanSources( message.sources );

		renderBody( view, sources );
		if ( streaming ) {
			return;
		}

		view.targets.clear();
		view.extra.replaceChildren();
		if ( sources.length ) {
			view.extra.append( el( 'p', 'sources-title', strings.sources ), buildSources( view, sources ) );
		}
		if ( 'stopped' === message.status ) {
			view.extra.append( el( 'p', 'note', strings.stopped ) );
		} else if ( 'error' === message.status ) {
			view.extra.append( el( 'p', 'error', core.messageFor( message.code, strings ) ) );
			if ( null !== questionFor( message ) ) {
				const retryButton = button( 'retry' );
				retryButton.textContent = strings.retry;
				retryButton.addEventListener( 'click', () => retry( view ) );
				view.extra.append( retryButton );
			}
		}
	}

	function renderBody( view, sources ) {
		const blocks = [];
		let items = null;
		core.formatAnswer( view.message.text, sources ).forEach( ( { type, parts } ) => {
			const block = el( 'li' === type ? 'li' : 'p' );
			block.dir = 'auto';
			block.append( ...parts.map( ( part ) => buildPart( view, part ) ) );
			if ( 'li' !== type ) {
				items = null;
				blocks.push( block );
				return;
			}
			if ( ! items ) {
				items = el( 'ul' );
				blocks.push( items );
			}
			items.append( block );
		} );
		view.body.replaceChildren( ...blocks );
	}

	function buildPart( view, part ) {
		if ( 'cite' === part.type ) {
			const cite = button( 'cite', fill( strings.show_source, part.n ) );
			cite.textContent = part.text;
			cite.addEventListener( 'click', () => {
				const target = view.targets.get( part.n );
				if ( target ) {
					target.focus();
				}
			} );
			return cite;
		}
		if ( 'strong' === part.type || 'code' === part.type ) {
			return el( part.type, '', part.text );
		}
		return document.createTextNode( part.text );
	}

	function buildSources( view, sources ) {
		const list = el( 'ol', 'sources' );
		// Safari drops the list role of lists drawn without markers.
		list.setAttribute( 'role', 'list' );
		sources.forEach( ( { n, title, url } ) => {
			const item = el( 'li' );
			let target;
			if ( url ) {
				target = link( url, title, 'noopener noreferrer nofollow' );
			} else {
				target = el( 'span', '', title );
				target.tabIndex = -1;
			}
			target.dir = 'auto';
			item.append( el( 'span', 'number', String( n ) ), target );
			list.append( item );
			if ( ! view.targets.has( n ) ) {
				view.targets.set( n, target );
			}
		} );
		return list;
	}

	// The question an answer belongs to, or null if storage no longer holds it.
	function questionFor( message ) {
		const previous = state.messages[ state.messages.indexOf( message ) - 1 ];
		return previous && 'user' === previous.role ? previous.text : null;
	}

	function isAtEnd() {
		const { scrollHeight, scrollTop, clientHeight } = ui.log;
		return scrollHeight - scrollTop - clientHeight < 40;
	}

	function scrollToEnd() {
		ui.log.scrollTop = ui.log.scrollHeight;
	}

	/* The composer */

	function onInputKey( event ) {
		// 229 is how Safari reports the Enter that ends a composition.
		if ( 'Enter' !== event.key || event.shiftKey || event.isComposing || 229 === event.keyCode ) {
			return;
		}
		event.preventDefault();
		submit();
	}

	function resizeInput() {
		ui.input.style.height = 'auto';
		// scrollHeight leaves out the borders.
		ui.input.style.height = ui.input.scrollHeight + 2 + 'px';
	}

	function isBlocked() {
		return null !== current || Date.now() < waitUntil;
	}

	function updateControls() {
		resizeInput();
		const streaming = null !== current;
		ui.send.hidden = streaming;
		ui.stopButton.hidden = ! streaming;
		ui.send.disabled = isBlocked() || '' === ui.input.value.trim();
		ui.list.querySelectorAll( '.retry' ).forEach( ( element ) => {
			element.disabled = isBlocked();
		} );
	}

	function submit() {
		const text = ui.input.value.trim();
		if ( isBlocked() || '' === text ) {
			return;
		}
		ui.input.value = '';
		const question = { role: 'user', text, sources: [] };
		const message = { role: 'assistant', text: '', sources: [], status: 'streaming' };
		state.messages.push( question, message );
		addView( question );
		ask( text, addView( message ) );
		scrollToEnd();
		ui.input.focus();
	}

	function retry( view ) {
		const question = questionFor( view.message );
		if ( isBlocked() || null === question ) {
			return;
		}
		Object.assign( view.message, { text: '', sources: [], status: 'streaming' } );
		delete view.message.code;
		ask( question, view );
		// The button that had the focus is gone.
		ui.input.focus();
	}

	// Blocks sending for a while, and says so once.
	function waitFor( seconds ) {
		const length = Math.min( Math.max( Math.ceil( seconds ), 1 ), 86400 );
		waitUntil = Date.now() + length * 1000;
		ui.notice.textContent = fill( strings.wait, duration( length ) );
		window.setTimeout( () => {
			waitUntil = 0;
			ui.notice.textContent = '';
			updateControls();
		}, length * 1000 );
	}

	function duration( seconds ) {
		let value = seconds;
		let unit = 'second';
		if ( seconds > 5400 ) {
			value = Math.ceil( seconds / 3600 );
			unit = 'hour';
		} else if ( seconds > 90 ) {
			value = Math.ceil( seconds / 60 );
			unit = 'minute';
		}
		const options = { style: 'unit', unit, unitDisplay: 'long' };
		try {
			return new Intl.NumberFormat( config.locale, options ).format( value );
		} catch ( error ) {
			// Some WordPress locales, such as pt_PT_ao90, are not language tags.
			return new Intl.NumberFormat( undefined, options ).format( value );
		}
	}

	/* Asking */

	// An error the visitor is told about, by a code of WPRAGCore.messageFor().
	class ChatError extends Error {
		constructor( code, retryAfter ) {
			super( code );
			this.code = code;
			this.retryAfter = retryAfter;
		}
	}

	async function ask( question, view ) {
		const run = {
			message: view.message,
			view,
			controller: new AbortController(),
			announced: '',
			announcedAt: Date.now(),
			frame: 0,
			finished: false,
		};
		current = run;
		view.extra.replaceChildren( el( 'p', 'note', strings.thinking ) );
		ui.announcer.replaceChildren();
		renderAnswer( view );
		updateControls();
		store.save( state );

		try {
			const response = await openStream( question, run.controller );
			const answer = core.createAnswer();
			await readStream( response, answer, run );
			finish( run, answer.state.status, answer.state.errorCode );
		} catch ( error ) {
			// After Stop the run is finished already, and this does nothing.
			finish( run, 'error', error instanceof ChatError ? error.code : 'generic', error.retryAfter );
		}
	}

	function stop() {
		if ( current ) {
			const run = current;
			finish( run, 'stopped' );
			run.controller.abort();
			ui.input.focus();
		}
	}

	function finish( run, status, code, retryAfter ) {
		if ( run.finished ) {
			return;
		}
		run.finished = true;
		current = null;
		window.cancelAnimationFrame( run.frame );

		const { message } = run;
		if ( 'done' === status ) {
			delete message.status;
			state.answered++;
		} else {
			message.status = status;
			if ( code ) {
				message.code = code;
			}
		}
		store.save( state );

		const follow = isAtEnd();
		announce( run, true );
		renderAnswer( run.view );
		if ( retryAfter ) {
			waitFor( retryAfter );
		}
		if ( shadow.activeElement === ui.stopButton ) {
			// The button is about to go, and the focus with it.
			ui.input.focus();
		}
		updateControls();
		if ( 'done' === status ) {
			afterCompletedAnswer( state );
		}
		if ( follow ) {
			scrollToEnd();
		}
	}

	/**
	 * EXTENSION POINT: the lead form. Called after each answer that ended with done, and
	 * never for stopped or failed ones. The form goes into ui.list, after the answer, when
	 * chatState.answered reaches config.leadAfter and chatState.lead is still null.
	 *
	 * @param {Object} chatState The stored state: { cid, messages, answered, lead }.
	 */
	function afterCompletedAnswer( chatState ) {} // eslint-disable-line no-unused-vars

	function scheduleRender( run ) {
		if ( run.frame ) {
			return;
		}
		run.frame = window.requestAnimationFrame( () => {
			run.frame = 0;
			const follow = isAtEnd();
			if ( run.message.text ) {
				run.view.extra.replaceChildren();
			}
			renderAnswer( run.view );
			announce( run, false );
			if ( follow ) {
				scrollToEnd();
			}
		} );
	}

	// Adds what is new to the log's hidden part, at most once a second and once at the end.
	function announce( run, finished ) {
		if ( ! finished && Date.now() - run.announcedAt < ANNOUNCE_EVERY_MS ) {
			return;
		}
		const next = core.nextAnnouncement( run.announced, run.message.text, finished );
		run.announced = next.announced;
		run.announcedAt = Date.now();
		if ( next.add ) {
			ui.announcer.append( el( 'p', '', next.add ) );
		}
		if ( finished ) {
			// By then it has been queued for speech, and reading the log by hand must not find it twice.
			const said = Array.from( ui.announcer.children );
			window.setTimeout( () => said.forEach( ( element ) => element.remove() ), 5000 );
		}
	}

	async function readStream( response, answer, run ) {
		const parser = core.createSseParser( ( name, data ) => answer.apply( name, data ) );
		const push = ( text ) => {
			parser.push( text );
			if ( ! run.finished ) {
				run.message.text = answer.state.text;
				run.message.sources = answer.state.sources;
				scheduleRender( run );
			}
		};

		let silence = null;
		try {
			if ( response.body && response.body.getReader ) {
				const reader = response.body.getReader();
				const decoder = new TextDecoder( 'utf-8' );
				// Aborting makes the read below fail.
				silence = core.createDeadline( SILENCE_MS, () => run.controller.abort() );
				for ( ;; ) {
					const { done, value } = await reader.read();
					if ( done ) {
						push( decoder.decode() );
						break;
					}
					silence.extend();
					push( decoder.decode( value, { stream: true } ) );
					if ( 'streaming' !== answer.state.status ) {
						// Nothing follows done or error, even if the connection stays open.
						reader.cancel().catch( () => {} );
						break;
					}
				}
			} else {
				push( await response.text() );
			}
		} catch ( error ) {
			// The connection broke or fell silent. finish() makes the answer a failure.
		}
		if ( silence ) {
			silence.stop();
		}
		parser.end();
		answer.finish();
	}

	/* Requests */

	// Resolves with the response of an accepted message.
	async function openStream( message, controller ) {
		let renewed = false;
		for ( ;; ) {
			const { pass, chatUrl } = await requestPass( controller.signal );
			const { response, body } = await withTimeout( CHAT_WAIT_MS, controller, async () => {
				const received = await request( chatUrl, {
					method: 'POST',
					headers: { 'Content-Type': 'application/json' },
					body: JSON.stringify( { pass, message } ),
					credentials: 'omit',
					signal: controller.signal,
				} );
				return { response: received, body: 200 === received.status ? null : await readJson( received ) };
			} );
			if ( 200 === response.status ) {
				return response;
			}

			const code = body && body.error && body.error.code;
			if ( ! renewed && [ 'invalid_pass', 'pass_used', 'forbidden' ].includes( code ) ) {
				renewed = true;
				if ( 'forbidden' === code ) {
					// The conversation is another visitor's: the cookie changed. Start a new one.
					state.cid = null;
				}
				continue;
			}
			throw new ChatError( 'string' === typeof code ? code : 'generic' );
		}
	}

	async function requestPass( signal ) {
		let renewed = false;
		for ( ;; ) {
			await getSession();
			const cid = UUID.test( state.cid ) ? state.cid : null;
			const { ok, body } = await requestWordpress( config.restUrl + 'pass', {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WPRAG-Nonce': nonce },
				body: JSON.stringify( cid ? { cid } : {} ),
			}, signal );
			if ( ok && body && 'string' === typeof body.pass && core.isChatUrl( body.chat_url, window.location.protocol ) ) {
				state.cid = body.cid;
				// Now, as the visitor may leave before the answer ends.
				store.save( state );
				return { pass: body.pass, chatUrl: body.chat_url };
			}
			const code = body && body.code;
			if ( ! renewed && [ 'wprag_bad_nonce', 'wprag_no_session' ].includes( code ) ) {
				renewed = true;
				nonce = null;
				continue;
			}
			if ( cid && 'wprag_bad_request' === code ) {
				// Only an altered conversation id can cause this. Go on without it.
				state.cid = null;
				continue;
			}
			throw wordpressError( body );
		}
	}

	// Gets the visitor's cookie and nonce, once for all who ask at the same time.
	function getSession() {
		if ( nonce ) {
			return Promise.resolve();
		}
		if ( ! sessionRequest ) {
			sessionRequest = requestSession().finally( () => {
				sessionRequest = null;
			} );
		}
		return sessionRequest;
	}

	async function requestSession() {
		// Without pretty permalinks the REST URL already has a query. The time is for
		// page caches that ignore the response's headers.
		const url = config.restUrl + 'session' + ( config.restUrl.includes( '?' ) ? '&' : '?' ) + '_=' + Date.now();
		const { ok, body } = await requestWordpress( url, {} );
		if ( ! ok || ! body || 'string' !== typeof body.nonce ) {
			throw wordpressError( body );
		}
		nonce = body.nonce;
	}

	function wordpressError( body ) {
		if ( body && 'wprag_rate_limited' === body.code ) {
			return new ChatError( 'rate_limited', Number( body.data && body.data.retry_after ) || 60 );
		}
		return new ChatError( 'generic' );
	}

	// Gets a whole JSON answer from WordPress, or fails in time.
	function requestWordpress( url, options, signal ) {
		const controller = new AbortController();
		if ( signal ) {
			signal.addEventListener( 'abort', () => controller.abort() );
			if ( signal.aborted ) {
				controller.abort();
			}
		}
		return withTimeout( WORDPRESS_WAIT_MS, controller, async () => {
			const response = await request( url, { ...options, credentials: 'same-origin', signal: controller.signal } );
			return { ok: response.ok, body: await readJson( response ) };
		} );
	}

	// Aborts work that takes too long, and reports it as unreachable.
	async function withTimeout( ms, controller, work ) {
		let expired = false;
		const deadline = core.createDeadline( ms, () => {
			expired = true;
			controller.abort();
		} );
		try {
			const result = await work();
			if ( expired ) {
				// It ended while a body was being read, which readJson() gives as null.
				throw new ChatError( 'unreachable' );
			}
			return result;
		} finally {
			deadline.stop();
		}
	}

	// A failed fetch says nothing about why. A refused origin looks the same as no connection.
	// A redirect fails too: following one would hand the pass and the message to another address.
	async function request( url, options ) {
		try {
			return await window.fetch( url, { ...options, cache: 'no-store', redirect: 'error' } );
		} catch ( error ) {
			throw new ChatError( 'unreachable' );
		}
	}

	async function readJson( response ) {
		try {
			return await response.json();
		} catch ( error ) {
			return null;
		}
	}
} )();
