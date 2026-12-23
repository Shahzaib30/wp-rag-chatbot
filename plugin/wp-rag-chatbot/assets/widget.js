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

	// The conversation: { cid, messages, answered, lead, leadFailures }, as WPRAGCore.createStore keeps it.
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
	// The lead form while it waits for the visitor: { element, fields, error, buttons, sending }.
	let lead = null;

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

		// Says why the input is off while the lead form has to be sent.
		const locked = el( 'p', 'locked' );
		locked.id = 'wprag-locked';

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

		panel.append( header, log, notice, locked, form );
		const footer = buildFooter();
		if ( footer ) {
			panel.append( footer );
		}

		panel.addEventListener( 'keydown', onPanelKey );
		// The page sees these as keys pressed on a div, and would run its shortcuts while the visitor types.
		[ 'keydown', 'keypress', 'keyup' ].forEach( ( type ) => panel.addEventListener( type, ( event ) => event.stopPropagation() ) );

		return { panel, header, log, list, announcer, notice, locked, form, input, send, stopButton };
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
		focusComposer();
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
		const stops = Array.from( ui.panel.querySelectorAll( 'button:not(:disabled), a[href], input:not(:disabled), textarea:not(:disabled), [tabindex="0"]' ) )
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
		maybeShowLead();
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
		const locked = isLocked();
		ui.input.disabled = locked;
		ui.locked.textContent = locked ? strings.lead_locked : '';
		if ( locked ) {
			ui.input.setAttribute( 'aria-describedby', ui.locked.id );
		} else {
			ui.input.removeAttribute( 'aria-describedby' );
		}
		ui.send.disabled = locked || isBlocked() || '' === ui.input.value.trim();
		ui.list.querySelectorAll( '.retry' ).forEach( ( element ) => {
			element.disabled = isBlocked();
		} );
	}

	function submit() {
		const text = ui.input.value.trim();
		if ( isLocked() || isBlocked() || '' === text ) {
			return;
		}
		ui.input.value = '';
		const question = { role: 'user', text, sources: [] };
		const message = { role: 'assistant', text: '', sources: [], status: 'streaming' };
		state.messages.push( question, message );
		addView( question );
		ask( text, addView( message ) );
		scrollToEnd();
		focusComposer();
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
		focusComposer();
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

	/* The lead form */

	// While a form that cannot be skipped is waiting, no new question can be asked, unless sending it keeps failing.
	function isLocked() {
		return core.isComposerLocked( null !== lead, config.leadSkippable, state.leadFailures );
	}

	// The input, or what stands in for it while it is off. A disabled element cannot take the focus.
	function focusComposer() {
		if ( ! isLocked() ) {
			ui.input.focus();
		} else if ( current ) {
			ui.stopButton.focus();
		} else {
			lead.fields.name.input.focus();
		}
	}

	// Shows the form once enough questions are answered, unless it was sent or skipped before.
	function maybeShowLead() {
		if ( lead || ! core.isLeadDue( state.answered, config.leadAfter, state.lead ) ) {
			return;
		}
		const active = shadow.activeElement;
		lead = buildLead();
		ui.list.append( lead.element );
		updateControls();

		// The focus is taken only from inside the panel, and not from a question being typed,
		// unless the input has just been switched off under it.
		const typing = active === ui.input && '' !== ui.input.value;
		if ( active && ui.panel.contains( active ) && ( ! typing || isLocked() ) ) {
			lead.fields.name.input.focus();
		}
	}

	// A label, its control and the place for what is wrong with it.
	function buildField( key, type, labelText, errorText ) {
		const row = el( 'div', 'checkbox' === type ? 'field consent' : 'field' );
		const input = el( 'input' );
		input.type = type;
		input.id = 'wprag-lead-' + key;
		input.required = true;
		const label = el( 'label', '', labelText );
		label.htmlFor = input.id;
		const error = el( 'p', 'field-error' );
		error.id = input.id + '-error';
		error.setAttribute( 'aria-live', 'polite' );
		if ( 'checkbox' === type ) {
			row.append( input, label );
		} else {
			input.dir = 'auto';
			input.autocomplete = key;
			row.append( label, input );
		}
		row.append( error );
		const field = { row, input, error, errorText };
		// What was wrong may not be any more.
		input.addEventListener( 'input', () => markField( field, false ) );
		return field;
	}

	function buildLead() {
		const element = el( 'form', 'lead' );
		// The messages are the widget's own, so that they are translated with it.
		element.noValidate = true;
		const title = el( 'p', 'lead-title', strings.lead_title );
		title.id = 'wprag-lead-title';
		element.setAttribute( 'aria-labelledby', title.id );

		const fields = {
			name: buildField( 'name', 'text', strings.lead_name, strings.lead_name_error ),
			email: buildField( 'email', 'email', strings.lead_email, strings.lead_email_error ),
			consent: buildField( 'consent', 'checkbox', config.consentText, strings.lead_consent_error ),
		};
		fields.name.input.maxLength = 100;
		fields.email.input.maxLength = 254;

		const url = core.safeUrl( config.privacyUrl );
		if ( url ) {
			// Beside the label, not in it: the label's click ticks the box.
			const privacy = link( url, strings.privacy, 'noopener noreferrer' );
			privacy.className = 'privacy';
			fields.consent.row.insertBefore( privacy, fields.consent.error );
		}

		const error = el( 'p', 'error' );
		error.setAttribute( 'aria-live', 'polite' );

		const buttons = el( 'div', 'lead-buttons' );
		const send = el( 'button', 'lead-send', strings.lead_send );
		send.type = 'submit';
		buttons.append( send );
		if ( config.leadSkippable ) {
			const skip = button( 'lead-skip' );
			skip.textContent = strings.lead_skip;
			skip.addEventListener( 'click', () => {
				if ( ! lead.sending ) {
					lead.element.remove();
					endLead( 'skipped' );
					focusComposer();
				}
			} );
			buttons.append( skip );
		}

		element.append( title, fields.name.row, fields.email.row, fields.consent.row, error, buttons );
		element.addEventListener( 'submit', ( event ) => {
			event.preventDefault();
			sendLead();
		} );
		return { element, fields, error, buttons, sending: false };
	}

	// Records what became of the form, and nothing that was typed into it.
	function endLead( outcome ) {
		state.lead = outcome;
		store.save( state );
		lead = null;
		updateControls();
	}

	function markField( field, invalid ) {
		field.error.textContent = invalid ? field.errorText : '';
		if ( invalid ) {
			field.input.setAttribute( 'aria-invalid', 'true' );
			field.input.setAttribute( 'aria-describedby', field.error.id );
		} else {
			field.input.removeAttribute( 'aria-invalid' );
			field.input.removeAttribute( 'aria-describedby' );
		}
	}

	// The buttons are not disabled while sending, as the focused one would lose the focus.
	function setSending( form, sending ) {
		form.sending = sending;
		Array.from( form.buttons.children ).forEach( ( element ) => element.setAttribute( 'aria-disabled', String( sending ) ) );
	}

	// What is typed here goes to WordPress only, and is kept nowhere in the browser.
	async function sendLead() {
		const form = lead;
		if ( ! form || form.sending ) {
			return;
		}
		const { name, email, consent } = form.fields;
		const wrong = [
			[ name, '' === name.input.value.trim() ],
			[ email, '' === email.input.value || ! email.input.validity.valid ],
			[ consent, ! consent.input.checked ],
		].filter( ( [ field, invalid ] ) => {
			markField( field, invalid );
			return invalid;
		} );
		form.error.textContent = '';
		if ( wrong.length ) {
			wrong[ 0 ][ 0 ].input.focus();
			return;
		}

		setSending( form, true );
		let answer = null;
		try {
			answer = await postToWordpress( 'lead', {
				name: name.input.value.trim(),
				email: email.input.value,
				consent: true,
				page_url: window.location.href.split( '#' )[ 0 ],
				cid: UUID.test( state.cid ) ? state.cid : '',
			} );
		} catch ( error ) {
			// Not reached, or no session to be had.
			answer = { body: { code: 'rate_limited' === error.code ? 'wprag_rate_limited' : '' } };
		}
		setSending( form, false );

		const outcome = core.leadOutcome( answer.status, answer.body );
		if ( 'sent' === outcome.type ) {
			const hadFocus = form.element.contains( shadow.activeElement );
			const thanks = el( 'p', 'lead-thanks', strings.lead_thanks );
			form.element.replaceChildren( thanks );
			form.element.removeAttribute( 'aria-labelledby' );
			endLead( 'sent' );
			if ( hadFocus ) {
				focusComposer();
			}
			return;
		}

		if ( 'field' === outcome.type ) {
			markField( form.fields[ outcome.field ], true );
			form.fields[ outcome.field ].input.focus();
			return;
		}
		form.error.textContent = 'rate_limited' === outcome.type ? strings.lead_rate_limited : strings.lead_failed;
		state.leadFailures++;
		store.save( state );
		updateControls();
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
			focusComposer();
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
			focusComposer();
		}
		updateControls();
		if ( 'done' === status ) {
			afterCompletedAnswer();
		}
		if ( follow ) {
			scrollToEnd();
		}
	}

	/**
	 * Called after each answer that ended with done, and never for stopped or failed ones.
	 */
	function afterCompletedAnswer() {
		maybeShowLead();
	}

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
		for ( ;; ) {
			const cid = UUID.test( state.cid ) ? state.cid : null;
			const { ok, body } = await postToWordpress( 'pass', cid ? { cid } : {}, signal );
			if ( ok && body && 'string' === typeof body.pass && core.isChatUrl( body.chat_url, window.location.protocol ) ) {
				state.cid = body.cid;
				// Now, as the visitor may leave before the answer ends.
				store.save( state );
				return { pass: body.pass, chatUrl: body.chat_url };
			}
			if ( cid && body && 'wprag_bad_request' === body.code ) {
				// Only an altered conversation id can cause this. Go on without it.
				state.cid = null;
				continue;
			}
			throw wordpressError( body );
		}
	}

	// Posts to one of the plugin's routes. A nonce or cookie that has run out is renewed, once.
	async function postToWordpress( route, data, signal ) {
		let renewed = false;
		for ( ;; ) {
			await getSession();
			const answer = await requestWordpress( config.restUrl + route, {
				method: 'POST',
				headers: { 'Content-Type': 'application/json', 'X-WPRAG-Nonce': nonce },
				body: JSON.stringify( data ),
			}, signal );
			const code = answer.body && answer.body.code;
			if ( renewed || ! [ 'wprag_bad_nonce', 'wprag_no_session' ].includes( code ) ) {
				return answer;
			}
			renewed = true;
			nonce = null;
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
			return { ok: response.ok, status: response.status, body: await readJson( response ) };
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
