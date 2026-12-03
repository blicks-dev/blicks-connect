// Capture real saved markup for core blocks from the block editor, into
// resources/block-examples.json, which `site-get-block-examples` serves.
//
// Run against any WordPress site you can sign in to (a local Playground is enough), once per
// WordPress release:
//
//   PLAYWRIGHT=/path/to/node_modules/playwright-core/index.mjs \
//   WP_USER=admin WP_PASS=password node tools/examples/capture.mjs http://127.0.0.1:9400
//
// Each example is built with wp.blocks.createBlock() and written with wp.blocks.serialize(), the
// editor's own save path, then parsed back and checked valid, so the markup is exactly what the
// editor accepts.

import { mkdir, writeFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';

const site = ( process.argv[ 2 ] || '' ).replace( /\/$/, '' );

if ( ! site ) {
	console.error( 'Usage: node tools/examples/capture.mjs <site-url>' );
	process.exit( 1 );
}

const { chromium } = await import( process.env.PLAYWRIGHT || 'playwright-core' );
const out = fileURLToPath( new URL( '../../resources/block-examples.json', import.meta.url ) );

const IMG = 'https://images.example.com/photo.jpg';

// [ name, block, attributes, inner blocks ]. Inner blocks use the same shape without a name.
const EXAMPLES = [
	[ 'paragraph', 'core/paragraph', { content: 'A plain paragraph with a <a href="https://example.com">link</a> and <strong>bold</strong> text.' } ],
	[ 'paragraph-styled', 'core/paragraph', { content: 'Centred, large, coloured text.', style: { typography: { textAlign: 'center' } }, fontSize: 'large', textColor: 'contrast' } ],
	[ 'heading-h1', 'core/heading', { level: 1, content: 'Page title' } ],
	[ 'heading-h2-centred', 'core/heading', { level: 2, content: 'Section title', style: { typography: { textAlign: 'center' } } } ],
	[ 'buttons-one', 'core/buttons', {}, [ [ 'core/button', { text: 'Get started', url: '/contact' } ] ] ],
	[ 'buttons-two-centred', 'core/buttons', { layout: { type: 'flex', justifyContent: 'center' } }, [
		[ 'core/button', { text: 'Primary', url: '/start', backgroundColor: 'contrast', textColor: 'base' } ],
		[ 'core/button', { text: 'Secondary', url: '/more', className: 'is-style-outline' } ],
	] ],
	[ 'image', 'core/image', { url: IMG, alt: 'Describe the image', sizeSlug: 'large' } ],
	[ 'image-caption-rounded', 'core/image', { url: IMG, alt: 'Describe the image', caption: 'A caption', sizeSlug: 'large', style: { border: { radius: '12px' } } } ],
	[ 'image-linked', 'core/image', { url: IMG, alt: 'Describe the image', href: 'https://example.com', linkDestination: 'custom' } ],
	[ 'cover-image', 'core/cover', { url: IMG, dimRatio: 50, minHeight: 600, minHeightUnit: 'px', isDark: true, align: 'full' }, [
		[ 'core/heading', { level: 1, content: 'Hero headline', style: { typography: { textAlign: 'center' } } } ],
		[ 'core/paragraph', { content: 'A short line under the headline.', style: { typography: { textAlign: 'center' } } } ],
		[ 'core/buttons', { layout: { type: 'flex', justifyContent: 'center' } }, [ [ 'core/button', { text: 'Book now', url: '/book' } ] ] ],
	] ],
	[ 'cover-colour', 'core/cover', { overlayColor: 'contrast', dimRatio: 100, minHeight: 400, minHeightUnit: 'px', isDark: true }, [
		[ 'core/heading', { level: 2, content: 'On a colour background', style: { typography: { textAlign: 'center' } } } ],
	] ],
	[ 'group-section', 'core/group', { tagName: 'section', align: 'full', backgroundColor: 'base-2', layout: { type: 'constrained' }, style: { spacing: { padding: { top: 'var:preset|spacing|60', bottom: 'var:preset|spacing|60', left: 'var:preset|spacing|40', right: 'var:preset|spacing|40' } } } }, [
		[ 'core/heading', { level: 2, content: 'A section' } ],
		[ 'core/paragraph', { content: 'Content inside a full-width section with padding from the spacing scale.' } ],
	] ],
	[ 'group-row', 'core/group', { layout: { type: 'flex', flexWrap: 'nowrap', justifyContent: 'space-between' } }, [
		[ 'core/paragraph', { content: 'Left' } ],
		[ 'core/paragraph', { content: 'Right' } ],
	] ],
	[ 'group-grid', 'core/group', { layout: { type: 'grid', columnCount: 3 } }, [
		[ 'core/paragraph', { content: 'One' } ],
		[ 'core/paragraph', { content: 'Two' } ],
		[ 'core/paragraph', { content: 'Three' } ],
	] ],
	[ 'columns-two', 'core/columns', {}, [
		[ 'core/column', {}, [ [ 'core/heading', { level: 3, content: 'Left column' } ], [ 'core/paragraph', { content: 'Text.' } ] ] ],
		[ 'core/column', {}, [ [ 'core/image', { url: IMG, alt: 'Describe the image' } ] ] ],
	] ],
	[ 'columns-three-widths', 'core/columns', { verticalAlignment: 'center' }, [
		[ 'core/column', { width: '25%', verticalAlignment: 'center' }, [ [ 'core/paragraph', { content: 'Narrow' } ] ] ],
		[ 'core/column', { width: '50%', verticalAlignment: 'center' }, [ [ 'core/paragraph', { content: 'Wide' } ] ] ],
		[ 'core/column', { width: '25%', verticalAlignment: 'center' }, [ [ 'core/paragraph', { content: 'Narrow' } ] ] ],
	] ],
	[ 'list', 'core/list', {}, [ [ 'core/list-item', { content: 'First item' } ], [ 'core/list-item', { content: 'Second item' } ] ] ],
	[ 'list-ordered', 'core/list', { ordered: true }, [ [ 'core/list-item', { content: 'Step one' } ], [ 'core/list-item', { content: 'Step two' } ] ] ],
	[ 'quote', 'core/quote', { citation: 'A. Person' }, [ [ 'core/paragraph', { content: 'A memorable thing someone said.' } ] ] ],
	[ 'pullquote', 'core/pullquote', { value: 'A pulled-out quote.', citation: 'Source' } ],
	[ 'separator', 'core/separator', {} ],
	[ 'spacer', 'core/spacer', { height: '48px' } ],
	[ 'media-text', 'core/media-text', { mediaUrl: IMG, mediaType: 'image', mediaAlt: 'Describe the image' }, [
		[ 'core/heading', { level: 3, content: 'Beside an image' } ],
		[ 'core/paragraph', { content: 'Text next to the media.' } ],
	] ],
	[ 'details', 'core/details', { summary: 'A question?' }, [ [ 'core/paragraph', { content: 'The answer.' } ] ] ],
	[ 'table', 'core/table', { hasFixedLayout: true, head: [ { cells: [ { content: 'Plan', tag: 'th' }, { content: 'Price', tag: 'th' } ] } ], body: [ { cells: [ { content: 'Basic', tag: 'td' }, { content: '$10', tag: 'td' } ] } ] } ],
	[ 'gallery', 'core/gallery', { linkTo: 'none', columns: 2 }, [
		[ 'core/image', { url: IMG, alt: 'First' } ],
		[ 'core/image', { url: IMG, alt: 'Second' } ],
	] ],
	[ 'embed-youtube', 'core/embed', { url: 'https://www.youtube.com/watch?v=dQw4w9WgXcQ', type: 'video', providerNameSlug: 'youtube', responsive: true, className: 'wp-embed-aspect-16-9 wp-has-aspect-ratio' } ],
	[ 'social-links', 'core/social-links', {}, [ [ 'core/social-link', { service: 'instagram', url: 'https://instagram.com/example' } ], [ 'core/social-link', { service: 'x', url: 'https://x.com/example' } ] ] ],
	[ 'navigation-menu', 'core/navigation', { ref: 123 } ],
	[ 'navigation-links', 'core/navigation-link', { label: 'About', url: '/about', kind: 'custom' } ],
	[ 'navigation-submenu', 'core/navigation-submenu', { label: 'Services', url: '/services', kind: 'custom' }, [ [ 'core/navigation-link', { label: 'Design', url: '/services/design', kind: 'custom' } ] ] ],
	[ 'site-title', 'core/site-title', { level: 0 } ],
	[ 'site-logo', 'core/site-logo', { width: 120 } ],
	[ 'query-posts', 'core/query', { queryId: 1, query: { perPage: 3, pages: 0, offset: 0, postType: 'post', order: 'desc', orderBy: 'date', inherit: false } }, [
		[ 'core/post-template', { layout: { type: 'grid', columnCount: 3 } }, [
			[ 'core/post-featured-image', { isLink: true, aspectRatio: '4/3' } ],
			[ 'core/post-title', { isLink: true, level: 3 } ],
			[ 'core/post-excerpt', {} ],
		] ],
	] ],
	[ 'html', 'core/html', { content: '<div class="custom">Raw HTML, kept as written.</div>' } ],
];

const browser = await chromium.launch( { channel: process.env.CHROME_CHANNEL || 'chrome' } );
const page = await browser.newPage();

await page.goto( `${ site }/wp-login.php` );
await page.fill( '#user_login', process.env.WP_USER || 'admin' );
await page.fill( '#user_pass', process.env.WP_PASS || 'password' );
await Promise.all( [ page.waitForNavigation(), page.click( '#wp-submit' ) ] );
await page.goto( `${ site }/wp-admin/post-new.php?post_type=page` );
await page.waitForFunction( () => window.wp?.blocks?.getBlockTypes?.().length > 50, null, { timeout: 60000 } );

const result = await page.evaluate( ( examples ) => {
	const { createBlock, serialize, parse } = window.wp.blocks;
	const unknown = [];
	const build = ( [ block, attributes, inner = [] ] ) => {
		const known = window.wp.blocks.getBlockType( block )?.attributes || {};

		// createBlock() drops attributes a block no longer has, silently: refuse instead.
		Object.keys( attributes ).filter( ( key ) => ! ( key in known ) ).forEach( ( key ) => unknown.push( `${ block }.${ key }` ) );

		return createBlock( block, attributes, inner.map( build ) );
	};
	const done = [];
	const failed = [];

	for ( const [ name, block, attributes, inner ] of examples ) {
		try {
			unknown.length = 0;
			const markup = serialize( [ build( [ block, attributes, inner ] ) ] );

			if ( unknown.length ) {
				failed.push( `${ name }: unknown attributes ${ unknown.join( ', ' ) }` );
				continue;
			}

			const invalid = [];
			const walk = ( blocks ) => blocks.forEach( ( b ) => {
				if ( ! b.isValid ) {
					invalid.push( b.name );
				}
				walk( b.innerBlocks );
			} );
			walk( parse( markup ) );

			if ( invalid.length ) {
				failed.push( `${ name }: invalid after parse (${ invalid.join( ', ' ) })` );
			} else {
				done.push( { name, block, markup } );
			}
		} catch ( error ) {
			failed.push( `${ name }: ${ error.message }` );
		}
	}

	return { done, failed, version: window.wp.data.select( 'core' ).getSite?.()?.version || '' };
}, EXAMPLES );

const wordpress = result.version || ( await page.evaluate( () => document.querySelector( '#footer-upgrade' )?.textContent?.replace( /[^0-9.]/g, '' ) || '' ) );

await browser.close();

if ( result.failed.length ) {
	console.error( 'Not captured:\n  ' + result.failed.join( '\n  ' ) );
}

await mkdir( new URL( '../../resources/', import.meta.url ), { recursive: true } );
await writeFile( out, JSON.stringify( { wordpress, examples: result.done }, null, '\t' ) + '\n' );
console.log( `Wrote ${ result.done.length } examples (WordPress ${ wordpress || 'unknown' }) to ${ out }` );
