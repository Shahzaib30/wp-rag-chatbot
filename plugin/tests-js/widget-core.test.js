'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const core = require( '../wp-rag-chatbot/assets/widget-core.js' );

// The example stream of backend/API.md, "Stream events".
const STREAM = [
	'event: meta',
	'data: {"conversation_id": "61160268-7772-4fa3-a7eb-b5082c84ed20", "message_id": "2817bcd6-341e-49c0-8f8b-afc48f4ae962"}',
	'',
	'event: token',
	'data: {"text": "Orders to the EU "}',
	'',
	'event: token',
	'data: {"text": "arrive in 3-5 days [1]."}',
	'',
	'event: sources',
	'data: {"sources": [{"n": 1, "title": "Shipping", "url": "https://shop.test/shipping"}]}',
	'',
	'event: done',
	'data: {}',
	'',
	'',
].join( '\n' );

const NAMES = [ 'meta', 'token', 'token', 'sources', 'done' ];

function collect( chunks ) {
	const events = [];
	const parser = core.createSseParser( ( name, data ) => events.push( [ name, data ] ) );
	chunks.forEach( ( chunk ) => parser.push( chunk ) );
	parser.end();
	return events;
}

const names = ( events ) => events.map( ( event ) => event[ 0 ] );

test( 'parser: the example stream fed one character at a time', () => {
	const events = collect( [ ...STREAM ] );
	assert.deepEqual( names( events ), NAMES );
	assert.equal( events[ 1 ][ 1 ].text, 'Orders to the EU ' );
	assert.equal( events[ 3 ][ 1 ].sources[ 0 ].url, 'https://shop.test/shipping' );
} );

test( 'parser: CRLF endings, split at every boundary', () => {
	const crlf = STREAM.replace( /\n/g, '\r\n' );
	const whole = collect( [ crlf ] );
	assert.deepEqual( names( whole ), NAMES );
	for ( let i = 0; i <= crlf.length; i++ ) {
		assert.deepEqual( collect( [ crlf.slice( 0, i ), crlf.slice( i ) ] ), whole, 'split at ' + i );
	}
} );

test( 'parser: a heartbeat between events is ignored', () => {
	const events = collect( [ ': hb\n\nevent: token\ndata: {"text":"a"}\n\n: hb\n\n: hb\nevent: done\ndata: {}\n\n' ] );
	assert.deepEqual( names( events ), [ 'token', 'done' ] );
} );

test( 'parser: data lines are joined with a newline, and only one leading space is dropped', () => {
	const events = collect( [ 'event: token\ndata: {"text":\ndata:"  a  "}\n\n' ] );
	assert.deepEqual( events, [ [ 'token', { text: '  a  ' } ] ] );
} );

test( 'parser: data that is not JSON and events without data are ignored', () => {
	const events = collect( [ 'event: token\ndata: {oops\n\nevent: done\n\ndata: 1\n\n' ] );
	assert.deepEqual( events, [ [ 'message', 1 ] ] );
} );

test( 'parser: an event cut off before its blank line is not reported', () => {
	assert.deepEqual( collect( [ 'event: done\ndata: {}\n' ] ), [] );
} );

test( 'parser: an oversized event is dropped and the next one is read', () => {
	const next = '\n\nevent: done\ndata: {}\n\n';
	const huge = [
		// One endless line.
		[ 'event: token\ndata: "', 'x'.repeat( 600000 ), 'x'.repeat( 600000 ), '"' ],
		// Many short lines.
		[ 'event: token\n', 'data: 1\n'.repeat( 100000 ), 'data: 1\n'.repeat( 100000 ) ],
		// A single chunk holding a complete but oversized event.
		[ 'data: "' + 'x'.repeat( 1100000 ) + '"' ],
	];
	huge.forEach( ( chunks ) => {
		assert.deepEqual( names( collect( [ ...chunks, next ] ) ), [ 'done' ] );
		assert.deepEqual( names( collect( [ ...chunks, '\r\n\r\nevent: done\r\ndata: {}\r\n\r\n' ] ) ), [ 'done' ] );
	} );
} );

test( 'parser: a long stream of small events is not limited', () => {
	const events = collect( [ ( 'data: "' + 'x'.repeat( 1000 ) + '"\n\n' ).repeat( 1500 ) ] );
	assert.equal( events.length, 1500 );
} );

const SOURCES = [ { n: 1, title: 'Shipping', url: 'https://shop.test/shipping' } ];

function answerFrom( events ) {
	const answer = core.createAnswer();
	events.forEach( ( [ name, data ] ) => answer.apply( name, data ) );
	return answer;
}

test( 'answer: answered order', () => {
	const answer = answerFrom( collect( [ STREAM ] ) );
	assert.equal( answer.state.text, 'Orders to the EU arrive in 3-5 days [1].' );
	assert.deepEqual( answer.state.sources, SOURCES );
	assert.equal( answer.state.status, 'done' );
	assert.equal( answer.state.errorCode, null );
} );

test( 'answer: fixed reply, replace sets the text and clears the sources', () => {
	const answer = answerFrom( [
		[ 'meta', {} ],
		[ 'token', { text: 'draft' } ],
		[ 'sources', { sources: SOURCES } ],
		[ 'replace', { text: "I don't know." } ],
		[ 'done', {} ],
	] );
	assert.equal( answer.state.text, "I don't know." );
	assert.deepEqual( answer.state.sources, [] );
	assert.equal( answer.state.status, 'done' );
} );

test( 'answer: failed order, and nothing is applied after the end', () => {
	const failed = answerFrom( [
		[ 'token', { text: 'a' } ],
		[ 'error', { code: 'model_unavailable', message: 'x' } ],
		[ 'token', { text: 'b' } ],
		[ 'done', {} ],
	] );
	failed.finish();
	assert.deepEqual( failed.state, { text: 'a', sources: [], status: 'error', errorCode: 'model_unavailable' } );

	const done = answerFrom( [ [ 'done', {} ], [ 'replace', { text: 'z' } ], [ 'error', { code: 'internal_error' } ] ] );
	done.finish();
	assert.deepEqual( done.state, { text: '', sources: [], status: 'done', errorCode: null } );
} );

test( 'answer: finish() without done gives stream_ended', () => {
	const answer = answerFrom( [ [ 'token', { text: 'a' } ] ] );
	answer.finish();
	assert.equal( answer.state.status, 'error' );
	assert.equal( answer.state.errorCode, 'stream_ended' );
} );

test( 'answer: unknown events and unusable data change nothing', () => {
	const answer = answerFrom( [
		[ 'meta', {} ],
		[ 'surprise', { text: 'x' } ],
		[ 'constructor', {} ],
		[ 'token', null ],
		[ 'token', { text: 5 } ],
		[ 'sources', { sources: 'no' } ],
	] );
	assert.deepEqual( answer.state, { text: '', sources: [], status: 'streaming', errorCode: null } );
} );

const text = ( value ) => ( { type: 'text', text: value } );

test( 'format: markup stays text and only a returned number is cited', () => {
	assert.deepEqual(
		core.formatAnswer( '<img src=x onerror=alert(1)> **hi** [1] [2] [1,000]', [ { n: 1 } ] ),
		[ {
			type: 'p',
			parts: [
				text( '<img src=x onerror=alert(1)> ' ),
				{ type: 'strong', text: 'hi' },
				text( ' ' ),
				{ type: 'cite', text: '[1]', n: 1 },
				text( ' [2] [1,000]' ),
			],
		} ]
	);
} );

test( 'format: paragraphs and list items', () => {
	assert.deepEqual( core.formatAnswer( 'one\ntwo\r\n\r\n- a\n* **b**\nthree\n \n-no', [] ), [
		{ type: 'p', parts: [ text( 'one\ntwo' ) ] },
		{ type: 'li', parts: [ text( 'a' ) ] },
		{ type: 'li', parts: [ { type: 'strong', text: 'b' } ] },
		{ type: 'p', parts: [ text( 'three' ) ] },
		{ type: 'p', parts: [ text( '-no' ) ] },
	] );
} );

test( 'format: code, links and citations inside bold', () => {
	assert.deepEqual( core.formatAnswer( '\x60a[1] **b**\x60 [text](url) **see [1] now**', SOURCES )[ 0 ].parts, [
		{ type: 'code', text: 'a[1] **b**' },
		text( ' [text](url) ' ),
		{ type: 'strong', text: 'see ' },
		{ type: 'cite', text: '[1]', n: 1 },
		{ type: 'strong', text: ' now' },
	] );
} );

test( 'format: unclosed or empty markers stay literal', () => {
	[ 'a **b', 'a \x60b', '****', '\x60\x60', '\x60\x60\x60js', 'a \x60b\nc\x60 d', '**a\n\nb**' ].forEach( ( input ) => {
		const blocks = core.formatAnswer( input, [] );
		const parts = blocks.flatMap( ( block ) => block.parts );
		assert.ok( parts.every( ( part ) => 'text' === part.type ), input );
		assert.equal( parts.map( ( part ) => part.text ).join( '' ), input.replace( '\n\n', '' ) );
	} );
	assert.deepEqual( core.formatAnswer( '**a** **b', [] )[ 0 ].parts, [ { type: 'strong', text: 'a' }, text( ' **b' ) ] );
} );

test( 'format: empty or missing input', () => {
	assert.deepEqual( core.formatAnswer( '', [] ), [] );
	assert.deepEqual( core.formatAnswer( undefined, undefined ), [] );
	assert.deepEqual( core.formatAnswer( '[1]', [ null ] )[ 0 ].parts, [ text( '[1]' ) ] );
} );

// A small seeded generator, so that a failure can be repeated.
function randomStrings( count ) {
	let seed = 20261223;
	const random = ( limit ) => {
		seed = ( seed * 48271 ) % 2147483647;
		return seed % limit;
	};
	const pieces = [ '[', ']', '*', '**', '\x60', '<', '>', '\n', '\r\n', ' ', '- ', '* ', 'a', 'b', '1', '2', '0', ',', '(', ')', '[1]', '[2]', '[3]', '<script>' ];
	return Array.from( { length: count }, () =>
		Array.from( { length: random( 40 ) }, () => pieces[ random( pieces.length ) ] ).join( '' )
	);
}

// What is left once the characters that formatting may consume are removed.
const visible = ( value ) => value.replace( /[*\x60\s-]/g, '' );

test( 'format: properties hold for generated strings', () => {
	const allowed = new Set( [ 'text', 'strong', 'code', 'cite' ] );
	const sources = [ { n: 1 }, { n: 3 } ];
	randomStrings( 500 ).forEach( ( input ) => {
		const label = JSON.stringify( input );
		const blocks = core.formatAnswer( input, sources );
		blocks.forEach( ( block ) => {
			assert.ok( 'p' === block.type || 'li' === block.type, label );
			block.parts.forEach( ( part ) => {
				assert.ok( allowed.has( part.type ), label );
				assert.equal( typeof part.text, 'string', label );
				if ( 'cite' === part.type ) {
					assert.ok( 1 === part.n || 3 === part.n, label );
					assert.equal( part.text, '[' + part.n + ']', label );
				}
			} );
		} );
		const output = blocks.flatMap( ( block ) => block.parts ).map( ( part ) => part.text ).join( '' );
		assert.equal( visible( output ), visible( input ), label );
		// Only markers are consumed: never more of them than the input had.
		for ( const marker of [ '*', '\x60', '-' ] ) {
			assert.ok( output.split( marker ).length <= input.split( marker ).length, label );
		}
	} );
} );

test( 'format: linear time on hostile input', () => {
	const size = 200000;
	[ '**', '[', '\x60', '\x60a', '**a', '[1', '\n', '- \n' ].forEach( ( unit ) => {
		const input = unit.repeat( Math.ceil( size / unit.length ) );
		const start = performance.now();
		core.formatAnswer( input, SOURCES );
		const took = performance.now() - start;
		assert.ok( took < 500, JSON.stringify( unit ) + ' took ' + took + ' ms' );
	} );
} );

test( 'readableTextColor picks the higher contrast', () => {
	assert.equal( core.readableTextColor( '#ffffff' ), '#000000' );
	assert.equal( core.readableTextColor( '#000000' ), '#ffffff' );
	assert.equal( core.readableTextColor( '#1f6feb' ), '#ffffff' );
	assert.equal( core.readableTextColor( '#FF0' ), '#000000' );
	assert.equal( core.readableTextColor( 'nonsense' ), '#ffffff' );
} );

test( 'safeUrl allows only http and https', () => {
	assert.equal( core.safeUrl( 'https://shop.test/a?b=1' ), 'https://shop.test/a?b=1' );
	assert.equal( core.safeUrl( 'HTTP://shop.test' ), 'HTTP://shop.test' );
	[ 'javascript:alert(1)', ' JavaScript:alert(1)', 'java\nscript:alert(1)', 'data:text/html,x', '/relative', '//shop.test', '', null, undefined, {} ].forEach( ( url ) => {
		assert.equal( core.safeUrl( url ), null, String( url ) );
	} );
} );

test( 'messageFor maps known codes and falls back to generic', () => {
	const codes = [ 'rate_limited', 'quota_exceeded', 'too_many_chats', 'message_too_long', 'unreachable', 'stream_ended', 'model_unavailable' ];
	const strings = { generic: 'g' };
	codes.forEach( ( code ) => {
		strings[ code ] = 'text for ' + code;
	} );
	codes.forEach( ( code ) => assert.equal( core.messageFor( code, strings ), 'text for ' + code ) );
	[ 'internal_error', 'constructor', '__proto__', undefined ].forEach( ( code ) => {
		assert.equal( core.messageFor( code, strings ), 'g' );
	} );
} );

function memory( initial ) {
	const items = new Map( undefined === initial ? [] : [ [ 'k', initial ] ] );
	return {
		getItem: ( key ) => ( items.has( key ) ? items.get( key ) : null ),
		setItem: ( key, value ) => items.set( key, String( value ) ),
	};
}

const FRESH = { cid: null, messages: [], answered: 0, lead: null, leadFailures: 0 };

test( 'store: saves and loads', () => {
	const store = core.createStore( memory(), 'k' );
	assert.deepEqual( store.load(), FRESH );
	const state = {
		cid: 'c',
		messages: [ { role: 'user', text: 'hi', sources: [] }, { role: 'assistant', text: 'yo [1]', sources: SOURCES } ],
		answered: 1,
		lead: 'skipped',
		leadFailures: 1,
	};
	store.save( state );
	assert.deepEqual( store.load(), state );
} );

test( 'store: survives malformed JSON and wrong shapes', () => {
	[ '{oops', 'null', '5', '[]', '"a"', '{}', '{"messages":5}' ].forEach( ( stored ) => {
		assert.deepEqual( core.createStore( memory( stored ), 'k' ).load(), FRESH, stored );
	} );
	const mixed = '{"cid":7,"answered":-1,"messages":[null,{"role":"user"},{"role":"user","text":"a"}]}';
	assert.deepEqual( core.createStore( memory( mixed ), 'k' ).load(), {
		...FRESH,
		messages: [ { role: 'user', text: 'a', sources: [] } ],
	} );
} );

test( 'store: keeps the last 200 messages', () => {
	const messages = Array.from( { length: 250 }, ( unused, i ) => ( { role: 'user', text: String( i ), sources: [] } ) );
	const loaded = core.createStore( memory( JSON.stringify( { ...FRESH, messages } ) ), 'k' ).load();
	assert.equal( loaded.messages.length, 200 );
	assert.equal( loaded.messages[ 0 ].text, '50' );

	const storage = memory();
	core.createStore( storage, 'k' ).save( { ...FRESH, messages } );
	assert.equal( JSON.parse( storage.getItem( 'k' ) ).messages.length, 200 );
} );

test( 'store: a storage that throws or is absent is not fatal', () => {
	const broken = {
		getItem: () => {
			throw new Error( 'denied' );
		},
		setItem: () => {
			throw new Error( 'full' );
		},
	};
	[ broken, null ].forEach( ( storage ) => {
		const store = core.createStore( storage, 'k' );
		assert.deepEqual( store.load(), FRESH );
		assert.doesNotThrow( () => store.save( FRESH ) );
	} );
} );

test( 'loads as a classic script that defines window.WPRAGCore', () => {
	const fs = require( 'node:fs' );
	const vm = require( 'node:vm' );
	const window = { URL };
	window.window = window;
	vm.runInNewContext( fs.readFileSync( require.resolve( '../wp-rag-chatbot/assets/widget-core.js' ), 'utf8' ), window );
	assert.deepEqual( Object.keys( window.WPRAGCore ).sort(), Object.keys( core ).sort() );
	assert.equal( window.WPRAGCore.safeUrl( 'https://a.test' ), 'https://a.test' );
} );

test( 'isLeadDue: once enough questions are answered, unless sent or skipped', () => {
	assert.equal( core.isLeadDue( 2, 3, null ), false );
	assert.equal( core.isLeadDue( 3, 3, null ), true );
	assert.equal( core.isLeadDue( 9, 3, null ), true );
	assert.equal( core.isLeadDue( 9, 0, null ), false );
	assert.equal( core.isLeadDue( 3, 3, 'sent' ), false );
	assert.equal( core.isLeadDue( 3, 3, 'skipped' ), false );
	assert.equal( core.isLeadDue( 3, 3, 'rubbish' ), true );
} );

test( 'leadOutcome: sent, a wrong field, too many attempts, or something to retry', () => {
	const bad = ( field ) => ( { code: 'wprag_bad_request', data: { field } } );
	assert.deepEqual( core.leadOutcome( 201, { ok: true } ), { type: 'sent' } );
	[ 'name', 'email', 'consent' ].forEach( ( field ) => assert.deepEqual( core.leadOutcome( 400, bad( field ) ), { type: 'field', field } ) );
	assert.deepEqual( core.leadOutcome( 429, { code: 'wprag_rate_limited' } ), { type: 'rate_limited' } );
	assert.deepEqual( core.leadOutcome( undefined, { code: 'wprag_rate_limited' } ), { type: 'rate_limited' } );
	[
		[ 400, bad( 'cid' ) ],
		[ 400, { code: 'wprag_bad_request' } ],
		[ 403, { code: 'wprag_bad_nonce' } ],
		[ 500, { code: 'wprag_storage_failed' } ],
		[ 503, null ],
		[ 200, { ok: true } ],
		[ undefined, undefined ],
	].forEach( ( [ status, body ] ) => assert.deepEqual( core.leadOutcome( status, body ), { type: 'retry' }, String( status ) ) );
} );

test( 'isComposerLocked: only a waiting form that cannot be skipped, until it has failed three times', () => {
	assert.equal( core.isComposerLocked( true, false, 0 ), true );
	assert.equal( core.isComposerLocked( true, false, 2 ), true );
	assert.equal( core.isComposerLocked( true, false, 3 ), false );
	assert.equal( core.isComposerLocked( true, false, 4 ), false );
	assert.equal( core.isComposerLocked( true, true, 0 ), false );
	assert.equal( core.isComposerLocked( false, false, 0 ), false );
} );

test( 'store: keeps the count of failed lead sends, and only a sensible one', () => {
	let saved = null;
	const store = core.createStore( { getItem: () => saved, setItem: ( key, value ) => ( saved = value ) }, 'k' );
	assert.equal( store.load().leadFailures, 0 );
	store.save( { messages: [], leadFailures: 2 } );
	assert.equal( store.load().leadFailures, 2 );
	[ -1, '3', 1.5, null ].forEach( ( leadFailures ) => {
		saved = JSON.stringify( { messages: [], leadFailures } );
		assert.equal( store.load().leadFailures, 0, String( leadFailures ) );
	} );
} );
