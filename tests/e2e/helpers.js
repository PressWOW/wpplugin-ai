/**
 * Shared Playwright helpers and error/asset guards for PressWOW AI E2E specs.
 *
 * @package
 */

const { expect } = require( '@wordpress/e2e-test-utils-playwright' );

function attachErrorGuards( page ) {
	const pageErrors = [];
	const failedAssets = [];

	page.on( 'pageerror', ( error ) => pageErrors.push( error.message ) );
	page.on( 'response', ( response ) => {
		const url = response.url();
		const status = response.status();
		const isAsset =
			url.includes( '/presswow-ai/assets/' ) ||
			url.includes( '/presswow-ai/build/' ) ||
			/\.(?:js|css)(?:\?|$)/.test( url );

		if (
			( isAsset && status >= 400 ) ||
			( url.includes( '/wp-json/pwai/' ) && status >= 500 )
		) {
			failedAssets.push( `${ status } ${ url }` );
		}
	} );

	return () => {
		expect( pageErrors, 'Unexpected uncaught page errors' ).toEqual( [] );
		expect(
			failedAssets,
			'Unexpected failed asset or 5xx responses'
		).toEqual( [] );
	};
}

async function resetE2EState( requestUtils ) {
	await requestUtils.rest( { method: 'POST', path: '/pwai-test/v1/reset' } );
}

async function setAIResponses( requestUtils, responses ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-test/v1/ai-responses',
		data: { responses },
	} );
}

async function setSettings( requestUtils, settings ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-test/v1/settings',
		data: { settings },
	} );
}

async function saveSettings( page ) {
	await Promise.all( [
		page.waitForURL( /settings-updated=true/ ),
		page.locator( '.pwai-settings-form input[type="submit"]' ).click(),
	] );
}

function contextSection( page, language = '' ) {
	return page.locator( `.pwai-context-section[data-lang="${ language }"]` );
}

function urlSection( page, language = '' ) {
	return page.locator( `.pwai-url-section[data-lang="${ language }"]` );
}

module.exports = {
	attachErrorGuards,
	contextSection,
	resetE2EState,
	saveSettings,
	setAIResponses,
	setSettings,
	urlSection,
};
