'use strict';

const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const loop = require( '../wp-rag-chatbot/admin/index-loop.js' );

const tick = ( changes = {} ) => ( {
	sent: 0,
	failed: 0,
	error: null,
	run_open: true,
	counts: { pending: 5 },
	...changes,
} );

// Feeds the same answer until the loop stops.
function repeat( answer, times = 50 ) {
	let errors = 0;
	for ( let n = 1; n <= times; n++ ) {
		const next = loop.afterTick( errors, answer );
		errors = next.errors;
		if ( next.stop ) {
			return { ...next, after: n };
		}
	}

	return { errors, stop: null };
}

test( 'the next batch is asked for at once after one that moved something', () => {
	const next = loop.afterTick( 3, tick( { sent: 20 } ) );

	assert.deepEqual( next, { errors: 0, delay: 0, stalled: false, stop: null } );
} );

test( 'stops when nothing is pending and no run is open', () => {
	const next = loop.afterTick( 0, tick( { sent: 5, run_open: false, counts: { pending: 0 } } ) );

	assert.equal( next.stop, 'done' );
} );

test( 'goes on while rows are pending without a run', () => {
	assert.equal( loop.afterTick( 0, tick( { sent: 5, run_open: false } ) ).stop, null );
} );

test( 'waits 5 seconds after an error, a lock or a failed request', () => {
	for ( const answer of [ tick( { error: 'wprag_unreachable' } ), tick( { error: 'locked' } ), null ] ) {
		assert.equal( loop.afterTick( 0, answer ).delay, 5000 );
	}
} );

test( 'waits after a batch that moved nothing, without counting it', () => {
	const next = loop.afterTick( 2, tick() );

	assert.deepEqual( next, { errors: 2, delay: 5000, stalled: false, stop: null } );
} );

test( 'stops after 10 consecutive errors', () => {
	for ( const answer of [ tick( { error: 'wprag_unreachable' } ), null ] ) {
		const next = repeat( answer );

		assert.equal( next.stop, 'errors' );
		assert.equal( next.after, 10 );
	}
} );

test( 'a lock neither counts nor clears the errors', () => {
	assert.equal( repeat( tick( { error: 'locked' } ) ).stop, null );
	assert.equal( loop.afterTick( 4, tick( { error: 'locked' } ) ).errors, 4 );
} );

test( 'a run whose end is never confirmed counts as errors and stops', () => {
	const stalled = tick( { counts: { pending: 0 } } );

	assert.equal( loop.afterTick( 0, stalled ).stalled, true );
	const next = repeat( stalled );
	assert.equal( next.stop, 'stalled' );
	assert.equal( next.after, 10 );
} );

test( 'a last batch that leaves the run open is not yet stalled', () => {
	const next = loop.afterTick( 0, tick( { sent: 3, counts: { pending: 0 } } ) );

	assert.equal( next.stalled, false );
	assert.equal( next.errors, 0 );
} );

test( 'pauses while the tab is hidden', async () => {
	const listeners = new Set();
	const doc = {
		hidden: true,
		addEventListener: ( type, listener ) => listeners.add( listener ),
		removeEventListener: ( type, listener ) => listeners.delete( listener ),
	};
	let resumed = false;
	const waited = loop.whenVisible( doc ).then( () => {
		resumed = true;
	} );

	await new Promise( setImmediate );
	assert.equal( resumed, false );

	doc.hidden = false;
	listeners.forEach( ( listener ) => listener() );
	await waited;

	assert.equal( resumed, true );
	assert.equal( listeners.size, 0 );
} );

// How many polls, 5 seconds apart, until the follow-up gives up.
function polls( follow, answer ) {
	for ( let n = 1; n <= 1000; n++ ) {
		if ( follow.step( { elapsed: 5000, ...answer( n ) } ) ) {
			return n;
		}
	}

	return null;
}

test( 'the follow-up ends when the service has nothing waiting', () => {
	assert.equal( polls( loop.createFollow( 3 ), ( n ) => ( { ok: true, waiting: 3 - n } ) ), 3 );
} );

test( 'the follow-up ends after 10 consecutive failures', () => {
	assert.equal( polls( loop.createFollow( 3 ), () => ( { ok: false, waiting: 3 } ) ), 10 );
} );

test( 'the follow-up ends when the count has not moved for 2 minutes', () => {
	assert.equal( polls( loop.createFollow( 3 ), () => ( { ok: true, waiting: 3 } ) ), 24 );
} );

test( 'the follow-up ends after 10 minutes even while the count moves', () => {
	assert.equal( polls( loop.createFollow( 1000 ), ( n ) => ( { ok: true, waiting: 1000 - n } ) ), 120 );
} );
