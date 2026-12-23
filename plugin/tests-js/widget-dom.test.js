'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const assets = path.join( __dirname, '../wp-rag-chatbot/assets' );
const core = require( path.join( assets, 'widget-core.js' ) );

test( 'widget.js never turns text into markup', () => {
	const source = fs.readFileSync( path.join( assets, 'widget.js' ), 'utf8' );
	[ 'innerHTML', 'outerHTML', 'insertAdjacentHTML', 'document.write', 'setHTML', 'createContextualFragment', 'DOMParser', 'srcdoc' ].forEach( ( name ) => {
		assert.equal( source.includes( name ), false, name );
	} );
} );

test( 'widget.css loads nothing from elsewhere', () => {
	const source = fs.readFileSync( path.join( assets, 'widget.css' ), 'utf8' );
	assert.doesNotMatch( source, /url\(|@import|@font-face|https?:/ );
} );

test( 'cleanSources: keeps every usable number and only http links', () => {
	assert.deepEqual(
		core.cleanSources( [
			null,
			5,
			'x',
			{},
			{ n: '1', title: 'text number' },
			{ n: 0, title: 'zero' },
			{ n: 1.5, title: 'fraction' },
			{ n: 1, title: 'Shipping', url: 'https://shop.test/a' },
			{ n: 2, title: 'Bad', url: 'javascript:alert(1)' },
			{ n: 3, title: { a: 1 }, url: 'https://shop.test/a' },
			{ n: 4 },
		] ),
		[
			{ n: 1, title: 'Shipping', url: 'https://shop.test/a' },
			{ n: 2, title: 'Bad', url: null },
			{ n: 3, title: 'https://shop.test/a', url: 'https://shop.test/a' },
			{ n: 4, title: '4', url: null },
		]
	);
	[ null, undefined, 'abc', 7, { length: 1 } ].forEach( ( value ) => assert.deepEqual( core.cleanSources( value ), [] ) );
} );

test( 'isChatUrl: https, or http from an http page or to this machine', () => {
	assert.equal( core.isChatUrl( 'https://api.test/v1/chat', 'https:' ), true );
	assert.equal( core.isChatUrl( 'http://api.test/v1/chat', 'https:' ), false );
	assert.equal( core.isChatUrl( 'http://api.test/v1/chat', 'http:' ), true );
	assert.equal( core.isChatUrl( 'http://localhost:8000/v1/chat', 'https:' ), true );
	assert.equal( core.isChatUrl( 'http://localhost.evil.test/v1/chat', 'https:' ), false );
	[ 'javascript:alert(1)', '//api.test/v1/chat', '/v1/chat', '', null, undefined ].forEach( ( url ) => {
		assert.equal( core.isChatUrl( url, 'http:' ), false, String( url ) );
	} );
} );

test( 'nextAnnouncement: gives only new, whole words, without formatting marks', () => {
	const first = core.nextAnnouncement( '', 'Orders **ship to** the E', false );
	assert.deepEqual( first, { announced: 'Orders ship to the ', add: 'Orders ship to the ' } );
	assert.equal( core.nextAnnouncement( first.announced, 'Orders **ship to** the E', false ).add, '' );
	const last = core.nextAnnouncement( first.announced, 'Orders **ship to** the EU.', true );
	assert.deepEqual( last, { announced: 'Orders ship to the EU.', add: 'EU.' } );
} );

test( 'nextAnnouncement: reads a replaced answer in full', () => {
	assert.equal( core.nextAnnouncement( 'Some answer ', 'Sorry, no.', true ).add, 'Sorry, no.' );
	assert.equal( core.nextAnnouncement( '', '', true ).add, '' );
} );

test( 'store: keeps the status of an answer that did not complete', () => {
	let saved = null;
	const store = core.createStore( { getItem: () => saved, setItem: ( key, value ) => ( saved = value ) }, 'k' );
	const answer = ( extra ) => ( { role: 'assistant', text: '', sources: [], ...extra } );
	store.save( {
		cid: null,
		answered: 0,
		lead: null,
		messages: [
			answer( { status: 'streaming' } ),
			answer( { status: 'stopped', code: 'x' } ),
			answer( { status: 'error', code: 'unreachable' } ),
			answer( { status: 'error', code: {} } ),
			answer( { status: 'done' } ),
			answer( { status: 'other' } ),
		],
	} );
	assert.deepEqual( store.load().messages, [
		answer( { status: 'streaming' } ),
		answer( { status: 'stopped' } ),
		answer( { status: 'error', code: 'unreachable' } ),
		answer( { status: 'error' } ),
		answer(),
		answer(),
	] );
} );
