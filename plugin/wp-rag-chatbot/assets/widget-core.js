/**
 * The chat widget's logic that needs no DOM: stream parsing, answer state, safe
 * formatting, colour contrast and storage. Loaded as a classic deferred script
 * (window.WPRAGCore) and by Node's test runner (module.exports).
 */
( function () {
	'use strict';

	const MAX_EVENT_CHARS = 1000000;
	const MAX_MESSAGES = 200;

	/**
	 * Reads a server-sent event stream that arrives in pieces of any size.
	 *
	 * @param {Function} onEvent Called with ( name, data ) for each complete event with JSON data.
	 * @return {Object} { push( text ), end() }.
	 */
	function createSseParser( onEvent ) {
		let line = '';
		let name = '';
		let data = [];
		let size = 0;
		// True while the rest of an oversized event is being thrown away.
		let skipping = false;

		function clearEvent() {
			name = '';
			data = [];
			size = 0;
		}

		function dispatch() {
			const eventName = name || 'message';
			const lines = data;
			clearEvent();
			if ( ! lines.length ) {
				return;
			}
			let parsed;
			try {
				parsed = JSON.parse( lines.join( '\n' ) );
			} catch ( error ) {
				return;
			}
			onEvent( eventName, parsed );
		}

		function endLine( raw ) {
			const content = raw.endsWith( '\r' ) ? raw.slice( 0, -1 ) : raw;
			if ( skipping ) {
				skipping = '' !== content;
				return;
			}
			if ( '' === content ) {
				dispatch();
				return;
			}
			if ( ':' === content[ 0 ] ) {
				return;
			}
			size += content.length;
			const colon = content.indexOf( ':' );
			const field = -1 === colon ? content : content.slice( 0, colon );
			let value = -1 === colon ? '' : content.slice( colon + 1 );
			if ( ' ' === value[ 0 ] ) {
				value = value.slice( 1 );
			}
			if ( 'event' === field ) {
				name = value;
			} else if ( 'data' === field ) {
				data.push( value );
			}
		}

		return {
			push( text ) {
				let start = 0;
				while ( start < text.length ) {
					const newline = text.indexOf( '\n', start );
					const stop = -1 === newline ? text.length : newline;
					line += text.slice( start, stop );
					start = stop + 1;

					if ( ! skipping && size + line.length > MAX_EVENT_CHARS ) {
						skipping = true;
						clearEvent();
					}
					// While skipping, all that matters is whether the line is blank.
					if ( skipping && '' !== line && '\r' !== line ) {
						line = 'x';
					}
					if ( -1 !== newline ) {
						endLine( line );
						line = '';
					}
				}
			},
			// An event without its closing blank line is incomplete and is discarded.
			end() {
				line = '';
				skipping = false;
				clearEvent();
			},
		};
	}

	/**
	 * Builds one answer from the stream events.
	 *
	 * @return {Object} { state, apply( name, data ), finish() }.
	 */
	function createAnswer() {
		const state = { text: '', sources: [], status: 'streaming', errorCode: null };

		function fail( code ) {
			state.status = 'error';
			state.errorCode = code;
		}

		return {
			state,
			apply( name, data ) {
				if ( 'streaming' !== state.status ) {
					return;
				}
				const body = data || {};
				if ( 'token' === name && 'string' === typeof body.text ) {
					state.text += body.text;
				} else if ( 'replace' === name && 'string' === typeof body.text ) {
					state.text = body.text;
					state.sources = [];
				} else if ( 'sources' === name && Array.isArray( body.sources ) ) {
					state.sources = body.sources;
				} else if ( 'done' === name ) {
					state.status = 'done';
				} else if ( 'error' === name ) {
					fail( 'string' === typeof body.code ? body.code : 'internal_error' );
				}
			},
			finish() {
				if ( 'streaming' === state.status ) {
					fail( 'stream_ended' );
				}
			},
		};
	}

	// In order: a run of backticks (literal), a code span, a bold marker, a citation.
	// Every alternative stops at the next backtick, newline or non-digit, which keeps
	// the scan linear.
	const INLINE = /(\x60{2,})|\x60([^\x60\n]+)\x60(?!\x60)|(\*\*)|\[([1-9]\d{0,8})\]/g;

	function parseInline( value, numbers ) {
		const tokens = [];
		let last = 0;
		let match;
		INLINE.lastIndex = 0;
		while ( null !== ( match = INLINE.exec( value ) ) ) {
			const [ whole, , code, marker, number ] = match;
			let token = null;
			if ( undefined !== code ) {
				token = { type: 'code', text: code };
			} else if ( undefined !== marker ) {
				token = { type: 'marker', text: whole };
			} else if ( undefined !== number && numbers.has( Number( number ) ) ) {
				token = { type: 'cite', text: whole, n: Number( number ) };
			}
			if ( null === token ) {
				continue;
			}
			if ( match.index > last ) {
				tokens.push( { type: 'text', text: value.slice( last, match.index ) } );
			}
			tokens.push( token );
			last = INLINE.lastIndex;
		}
		if ( last < value.length ) {
			tokens.push( { type: 'text', text: value.slice( last ) } );
		}

		// Pair the bold markers. One with no partner, or with nothing between it and
		// the next, stays literal.
		let open = -1;
		tokens.forEach( ( token, index ) => {
			if ( 'marker' !== token.type ) {
				return;
			}
			if ( -1 === open || index === open + 1 ) {
				open = index;
				return;
			}
			tokens[ open ].type = 'bold';
			token.type = 'bold';
			open = -1;
		} );

		const parts = [];
		let bold = false;
		tokens.forEach( ( token ) => {
			if ( 'bold' === token.type ) {
				bold = ! bold;
				return;
			}
			if ( 'code' === token.type || 'cite' === token.type ) {
				parts.push( token );
				return;
			}
			const type = bold ? 'strong' : 'text';
			const previous = parts[ parts.length - 1 ];
			if ( previous && previous.type === type ) {
				previous.text += token.text;
			} else {
				parts.push( { type, text: token.text } );
			}
		} );
		return parts;
	}

	/**
	 * Turns answer text into data for the interface to build elements from. It never
	 * returns HTML: every text must be inserted with textContent.
	 *
	 * @param {string} text    The answer.
	 * @param {Array}  sources The sources the backend returned.
	 * @return {Array} [ { type: 'p'|'li', parts: [ { type: 'text'|'strong'|'code'|'cite', text, n } ] } ].
	 */
	function formatAnswer( text, sources ) {
		const numbers = new Set( ( sources || [] ).filter( Boolean ).map( ( source ) => source.n ) );
		const blocks = [];
		let paragraph = [];

		function add( type, value ) {
			blocks.push( { type, parts: parseInline( value, numbers ) } );
		}

		function endParagraph() {
			if ( paragraph.length ) {
				add( 'p', paragraph.join( '\n' ) );
				paragraph = [];
			}
		}

		String( text || '' ).split( /\r?\n/ ).forEach( ( line ) => {
			if ( line.startsWith( '- ' ) || line.startsWith( '* ' ) ) {
				endParagraph();
				add( 'li', line.slice( 2 ) );
			} else if ( '' === line.trim() ) {
				endParagraph();
			} else {
				paragraph.push( line );
			}
		} );
		endParagraph();
		return blocks;
	}

	// Relative luminance as WCAG 2 defines it.
	function luminance( red, green, blue ) {
		const [ r, g, b ] = [ red, green, blue ].map( ( channel ) => {
			const c = channel / 255;
			return c <= 0.04045 ? c / 12.92 : Math.pow( ( c + 0.055 ) / 1.055, 2.4 );
		} );
		return 0.2126 * r + 0.7152 * g + 0.0722 * b;
	}

	/**
	 * The text colour, black or white, that contrasts more with a background.
	 *
	 * @param {string} hex #rgb or #rrggbb. Anything else gives white.
	 * @return {string} '#000000' or '#ffffff'.
	 */
	function readableTextColor( hex ) {
		const match = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec( String( hex ) );
		if ( ! match ) {
			return '#ffffff';
		}
		const digits = 3 === match[ 1 ].length ? match[ 1 ].replace( /./g, '$&$&' ) : match[ 1 ];
		const light = luminance( ...[ 0, 2, 4 ].map( ( i ) => parseInt( digits.slice( i, i + 2 ), 16 ) ) );
		const onBlack = ( light + 0.05 ) / 0.05;
		const onWhite = 1.05 / ( light + 0.05 );
		return onBlack > onWhite ? '#000000' : '#ffffff';
	}

	/**
	 * Allows only absolute http: and https: URLs as link targets.
	 *
	 * @param {string} url The URL.
	 * @return {?string} The URL, or null.
	 */
	function safeUrl( url ) {
		if ( 'string' !== typeof url ) {
			return null;
		}
		try {
			const { protocol } = new URL( url );
			return 'http:' === protocol || 'https:' === protocol ? url : null;
		} catch ( error ) {
			return null;
		}
	}

	const ERROR_CODES = [
		'rate_limited',
		'quota_exceeded',
		'too_many_chats',
		'message_too_long',
		'unreachable',
		'stream_ended',
		'model_unavailable',
	];

	/**
	 * The visitor text for an error code.
	 *
	 * @param {string} code    Error code.
	 * @param {Object} strings Texts keyed by the codes above, plus 'generic'.
	 * @return {string} The text.
	 */
	function messageFor( code, strings ) {
		return ERROR_CODES.includes( code ) ? strings[ code ] : strings.generic;
	}

	/**
	 * Keeps only what the interface may read of a list of sources. The list comes from
	 * the network or from storage, so nothing about it is certain.
	 *
	 * @param {*} sources The list as received.
	 * @return {Array} [ { n, title, url } ], where url is null unless it may be linked.
	 */
	function cleanSources( sources ) {
		return ( Array.isArray( sources ) ? sources : [] )
			.filter( ( source ) => source && Number.isInteger( source.n ) && source.n > 0 )
			.map( ( { n, title, url } ) => {
				const link = safeUrl( url );
				const name = 'string' === typeof title ? title.trim() : '';
				return { n, title: name || link || String( n ), url: link };
			} );
	}

	/**
	 * Tells whether a pass may be sent to an address: over https, or over http when the
	 * page itself is http or the address is this machine.
	 *
	 * @param {string} url          The chat URL from WordPress.
	 * @param {string} pageProtocol The page's location.protocol.
	 * @return {boolean} Whether to use it.
	 */
	function isChatUrl( url, pageProtocol ) {
		const safe = safeUrl( url );
		if ( null === safe ) {
			return false;
		}
		const { protocol, hostname } = new URL( safe );
		return 'https:' === protocol || 'http:' === pageProtocol || [ 'localhost', '127.0.0.1', '[::1]' ].includes( hostname );
	}

	/**
	 * Works out what a screen reader has yet to hear of an answer that is growing.
	 *
	 * @param {string}  announced What was announced so far, as returned before.
	 * @param {string}  text      The answer now.
	 * @param {boolean} finished  Whether the answer is complete. If not, its last word is held back.
	 * @return {Object} { announced, add }, where add is the text to announce now.
	 */
	function nextAnnouncement( announced, text, finished ) {
		let ready = text;
		if ( ! finished ) {
			ready = text.slice( 0, Math.max( text.lastIndexOf( ' ' ), text.lastIndexOf( '\n' ) ) + 1 );
		}
		ready = ready.replace( /\*\*|\x60/g, '' );
		// A replaced answer does not continue the old one, so all of it is new.
		return { announced: ready, add: ready.startsWith( announced ) ? ready.slice( announced.length ) : ready };
	}

	/**
	 * Calls back when a time has passed, unless it is extended or stopped before.
	 *
	 * @param {number}   ms       The time in milliseconds.
	 * @param {Function} onExpire Called at most once.
	 * @param {Object}   timers   { setTimeout, clearTimeout }, for tests.
	 * @return {Object} { extend(), stop() }, where extend starts the time again.
	 */
	function createDeadline( ms, onExpire, timers = globalThis ) {
		let ended = false;
		let timer = start();

		function start() {
			return timers.setTimeout( () => {
				ended = true;
				onExpire();
			}, ms );
		}

		return {
			extend() {
				if ( ! ended ) {
					timers.clearTimeout( timer );
					timer = start();
				}
			},
			stop() {
				ended = true;
				timers.clearTimeout( timer );
			},
		};
	}

	/**
	 * Tells whether it is time for the lead form.
	 *
	 * @param {number}  answered  How many questions were answered in this session.
	 * @param {number}  leadAfter After how many to ask; 0 never.
	 * @param {?string} lead      What became of the form: 'sent', 'skipped' or null.
	 * @return {boolean} Whether to show it.
	 */
	function isLeadDue( answered, leadAfter, lead ) {
		return leadAfter > 0 && answered >= leadAfter && 'sent' !== lead && 'skipped' !== lead;
	}

	/**
	 * What to show for WordPress's answer to a lead.
	 *
	 * @param {number} status The HTTP status; undefined when there was no answer.
	 * @param {Object} body   The JSON body.
	 * @return {Object} { type: 'sent'|'field'|'rate_limited'|'retry', field }.
	 */
	function leadOutcome( status, body ) {
		if ( 201 === status ) {
			return { type: 'sent' };
		}
		const code = body && body.code;
		const field = 'wprag_bad_request' === code && body.data && body.data.field;
		if ( [ 'name', 'email', 'consent' ].includes( field ) ) {
			return { type: 'field', field };
		}
		return { type: 'wprag_rate_limited' === code ? 'rate_limited' : 'retry' };
	}

	// After this many failed sends the visitor is not made to wait for the form.
	const LEAD_MAX_FAILURES = 3;

	/**
	 * Tells whether the message input is off until the lead form is sent.
	 *
	 * @param {boolean} shown     Whether the form is waiting.
	 * @param {boolean} skippable Whether it can be skipped.
	 * @param {number}  failures  Failed sends in this session, wrong fields not counted.
	 * @return {boolean} Whether the input is off.
	 */
	function isComposerLocked( shown, skippable, failures ) {
		return shown && ! skippable && failures < LEAD_MAX_FAILURES;
	}

	const UNFINISHED = [ 'streaming', 'stopped', 'error' ];

	// The status is kept only when the answer did not complete.
	function readMessage( { role, text, sources, status, code } ) {
		const message = { role, text, sources: Array.isArray( sources ) ? sources : [] };
		if ( UNFINISHED.includes( status ) ) {
			message.status = status;
			if ( 'error' === status && 'string' === typeof code ) {
				message.code = code;
			}
		}
		return message;
	}

	function readState( value ) {
		const state = { cid: null, messages: [], answered: 0, lead: null, leadFailures: 0 };
		if ( ! value || ! Array.isArray( value.messages ) ) {
			return state;
		}
		if ( 'string' === typeof value.cid ) {
			state.cid = value.cid;
		}
		state.messages = value.messages
			.filter( ( message ) => message && 'string' === typeof message.role && 'string' === typeof message.text )
			.slice( -MAX_MESSAGES )
			.map( readMessage );
		if ( Number.isInteger( value.answered ) && value.answered > 0 ) {
			state.answered = value.answered;
		}
		if ( undefined !== value.lead ) {
			state.lead = value.lead;
		}
		if ( Number.isInteger( value.leadFailures ) && value.leadFailures > 0 ) {
			state.leadFailures = value.leadFailures;
		}
		return state;
	}

	/**
	 * Keeps the conversation in a Web Storage object. A storage that is full,
	 * blocked or holds rubbish never stops the chat.
	 *
	 * @param {Storage} storage Usually window.sessionStorage.
	 * @param {string}  key     Item name.
	 * @return {Object} { load(), save( state ) }.
	 */
	function createStore( storage, key ) {
		return {
			load() {
				try {
					return readState( JSON.parse( storage.getItem( key ) ) );
				} catch ( error ) {
					return readState( null );
				}
			},
			save( state ) {
				try {
					storage.setItem( key, JSON.stringify( readState( state ) ) );
				} catch ( error ) {
					// The conversation then lasts only as long as the page.
				}
			},
		};
	}

	const core = {
		createSseParser,
		createAnswer,
		formatAnswer,
		readableTextColor,
		safeUrl,
		messageFor,
		cleanSources,
		isChatUrl,
		nextAnnouncement,
		createDeadline,
		isLeadDue,
		leadOutcome,
		isComposerLocked,
		createStore,
	};

	if ( 'undefined' !== typeof window ) {
		window.WPRAGCore = core;
	}
	if ( 'undefined' !== typeof module && module.exports ) {
		module.exports = core;
	}
} )();
