// Build resources/kits-examples.json, the Blicks Kits markup `site-get-block-examples` serves when
// Kits is active, from Kits' own recorded saved markup:
//
//   node tools/examples/kits.mjs ../blicks-kits
//
// Sources, all known-valid saved markup Kits writes itself:
// - tests/golden/<block>/<name>.blocks.html, the goldens Kits' e2e suite records;
// - resources/travel/templates/archive-trip.html, for Trip search, Trip filters and Trips heading;
// - resources/travel/patterns/single-trip-planner.html, for Trip section bar.
//
// Derived examples change only an attribute in a Kits block's own comment (a layout). Kits blocks
// are dynamic and save no HTML of their own, so such a change stays valid saved markup.
//
// Goldens pick the static demo's trips (101, 103): every example says to replace them.

import { readFile, readdir, writeFile } from 'node:fs/promises';
import { execFileSync } from 'node:child_process';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';

const kits = process.argv[ 2 ];

if ( ! kits ) {
	console.error( 'Usage: node tools/examples/kits.mjs <path-to-blicks-kits>' );
	process.exit( 1 );
}

const out = fileURLToPath( new URL( '../../resources/kits-examples.json', import.meta.url ) );
const PLACEHOLDER = 'Trip ids 101/103 are placeholders: replace them with an id (or slug) from kits-list-trips.';
const read = async ( path ) => ( await readFile( join( kits, path ), 'utf8' ) ).trim();
const examples = [];

const add = ( name, block, markup, description ) => {
	const placeholder = /"trip":10[0-9]\b/.test( markup );
	examples.push( { name, block, description: placeholder ? `${ description } ${ PLACEHOLDER }` : description, markup } );
};

// The Kits block a golden is about, else the Loop source its card is for (the innermost Kits source).
const subject = ( markup ) => {
	const block = markup.match( /<!-- wp:(blicks-kits\/[a-z-]+)/ );
	if ( block ) {
		return block[ 1 ];
	}
	const sources = [ ...markup.matchAll( /"source":"(blicks-kits\/[a-z-]+)"/g ) ].map( ( m ) => m[ 1 ] );
	return sources.at( -1 ) ?? 'blicks/loop';
};

const golden = join( kits, 'tests/golden' );

for ( const dir of ( await readdir( golden ) ).sort() ) {
	let files;
	try {
		files = ( await readdir( join( golden, dir ) ) ).filter( ( f ) => f.endsWith( '.blocks.html' ) ).sort();
	} catch {
		continue;
	}

	for ( const file of files ) {
		const id = file.replace( '.blocks.html', '' );
		const markup = await read( `tests/golden/${ dir }/${ file }` );
		const own = `blicks-kits/${ dir }`;
		const block = markup.includes( `<!-- wp:${ own }` ) ? own : subject( markup );
		const list = markup.match( /"source":"item","path":"([a-z_]+)"/ );
		const name = 'trips-starters' === dir ? `starter-${ id }` : `${ dir.replace( /^trips?-/, 'trip-' ) }-${ id }`.replace( /^(\w[\w-]*)-\1$/, '$1' );
		const layout = id === dir ? 'default' : id;
		let what = `${ block }, ${ layout } layout, inside a Trips Loop picking one trip (as Kits records it).`;
		if ( 'trips-starters' === dir ) {
			what = list
				? `Starter card "${ id }": a Loop over the picked trip's own ${ list[ 1 ] } list (source "item", path "${ list[ 1 ] }"), inside a Trips Loop.`
				: `Starter card "${ id }" for a Loop over ${ block }.`;
		}
		add( name, block, markup, what );
	}
}

// Whats-included's golden sits at the top level (recorded on a trip page): give it a trip.
const wiIndex = examples.findIndex( ( e ) => 'blicks-kits/whats-included' === e.block );
if ( wiIndex >= 0 ) {
	const wi = examples[ wiIndex ];
	wi.markup = `<!-- wp:blicks/loop {"source":"blicks-kits/trips","sourceArgs":{"which":"pick","trip":101},"limit":1,"layout":"list"} -->\n${ wi.markup }\n<!-- /wp:blicks/loop -->`;
	wi.name = 'whats-included-cost';
	wi.description = `blicks-kits/whats-included, cost layout (the default), inside a Trips Loop picking one trip. ${ PLACEHOLDER }`;
}

// Layouts drawn by the server from the same saved structure: only the block's own attribute differs.
const derive = ( from, block, attrs, name, description ) => {
	const base = examples.find( ( e ) => e.name === from );
	if ( ! base ) {
		throw new Error( `No example ${ from } to derive ${ name } from.` );
	}
	const markup = base.markup.replace( `<!-- wp:${ block } -->`, `<!-- wp:${ block } ${ JSON.stringify( attrs ) } -->` );
	if ( markup === base.markup ) {
		throw new Error( `${ from } has no bare ${ block } comment.` );
	}
	add( name, block, markup, description );
};

for ( const layout of [ 'panel', 'accordion', 'form', 'summary' ] ) {
	derive( 'book-trip', 'blicks-kits/book-trip', { layout }, `book-trip-${ layout }`, `blicks-kits/book-trip as an inline booking card, ${ layout } layout, beside Check availability.` );
}
derive( 'trip-dates', 'blicks-kits/trip-dates', { show: 'month' }, 'trip-dates-month', 'blicks-kits/trip-dates as a calendar month (show: month); the Departures Loop stays for its Sold out rule.' );
for ( const layout of [ 'days', 'check', 'value', 'bundle', 'cols' ] ) {
	const base = examples.find( ( e ) => 'whats-included-cost' === e.name );
	add(
		`whats-included-${ layout }`,
		'blicks-kits/whats-included',
		base.markup.replace( '<!-- wp:blicks-kits/whats-included {"uniqueId":"wi1"} -->', `<!-- wp:blicks-kits/whats-included {"uniqueId":"wi1","layout":"${ layout }"} -->` ),
		`blicks-kits/whats-included, ${ layout } layout, inside a Trips Loop picking one trip.`
	);
}

// Archive blocks: from the shipped Trips archive template.
const archive = await read( 'resources/travel/templates/archive-trip.html' );
const take = ( name ) => {
	const self = archive.match( new RegExp( `<!-- wp:blicks-kits/${ name }(?: \\{.*?\\})? /-->` ) );
	if ( self ) {
		return self[ 0 ];
	}
	const start = archive.indexOf( `<!-- wp:blicks-kits/${ name }` );
	const end = archive.indexOf( `<!-- /wp:blicks-kits/${ name } -->` );
	if ( start < 0 || end < 0 ) {
		throw new Error( `No ${ name } in archive-trip.html.` );
	}
	return archive.slice( start, end + `<!-- /wp:blicks-kits/${ name } -->`.length );
};
add( 'trip-search', 'blicks-kits/trip-search', take( 'trip-search' ), 'blicks-kits/trip-search with every field, from the Trips archive template.' );
add( 'trip-filters', 'blicks-kits/trip-filters', take( 'trip-filters' ), 'blicks-kits/trip-filters with its defaults, from the Trips archive template.' );
add( 'trips-heading', 'blicks-kits/trips-heading', take( 'trips-heading' ), 'blicks-kits/trips-heading around its Heading, from the Trips archive template.' );

// Trip section bar: from the shipped Planner single-trip pattern (it has no golden).
const planner = await read( 'resources/travel/patterns/single-trip-planner.html' );
const bar = planner.match( /<!-- wp:blicks-kits\/trip-sections(?: \{.*?\})? \/-->/ );
if ( ! bar ) {
	throw new Error( 'No trip-sections in single-trip-planner.html.' );
}
add( 'trip-sections', 'blicks-kits/trip-sections', bar[ 0 ], 'blicks-kits/trip-sections (Trip section bar) with its links, from the Planner single-trip pattern. Needs no trip; each target is the id of a section on the page.' );

let version = '';
try {
	version = execFileSync( 'git', [ '-C', kits, 'rev-parse', '--short', 'HEAD' ], { encoding: 'utf8' } ).trim();
} catch {}

await writeFile( out, JSON.stringify( { kits: version, examples }, null, '\t' ) + '\n' );
console.log( `${ examples.length } examples → ${ out }` );
