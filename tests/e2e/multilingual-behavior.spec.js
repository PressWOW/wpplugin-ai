/**
 * Shared multilingual behavior contract.
 *
 * This file runs unchanged in the Polylang-only and PressWOW
 * Multi-Language-only wp-env variants.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const provider = process.env.PRESSWOW_MULTILINGUAL_PROVIDER;
const expectedProviders = [ 'polylang', 'presswow-multilanguage' ];
const providerPlugins = {
	polylang: 'polylang/polylang.php',
	'presswow-multilanguage':
		'presswow-multilanguage/presswow-multilanguage.php',
};

const languages = [
	{
		code: 'en',
		slug: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		flag: 'en',
		flag_code: 'us',
		active: true,
		position: 0,
	},
	{
		code: 'de',
		slug: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		flag: 'de',
		flag_code: 'de',
		active: true,
		position: 1,
	},
];

if ( ! expectedProviders.includes( provider ) ) {
	throw new Error(
		'PRESSWOW_MULTILINGUAL_PROVIDER must select polylang or presswow-multilanguage.'
	);
}

const sourceUrl = 'https://example.org/presswow-ai-real-fetch';

function contextSection( page, language ) {
	return page.locator( `.pwai-context-section[data-lang="${ language }"]` );
}

function urlSection( page, language ) {
	return page.locator( `.pwai-url-section[data-lang="${ language }"]` );
}

async function saveSettings( page ) {
	await Promise.all( [
		page.waitForURL( /settings-updated=true/ ),
		page.getByRole( 'button', { name: 'Save Settings' } ).click(),
	] );
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

async function getOptions( requestUtils, keys ) {
	const query = keys
		.map( ( key ) => `keys[]=${ encodeURIComponent( key ) }` )
		.join( '&' );

	return requestUtils.rest( {
		path: `/pwai-e2e/v1/options?${ query }`,
	} );
}

async function prepareProvider( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-ai' );
	await requestUtils.rest( { method: 'POST', path: '/pwai-e2e/v1/reset' } );
	await requestUtils.deleteAllPosts();
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-e2e/v1/plugins/activate',
		data: { plugin: providerPlugins[ provider ] },
	} );

	if ( provider === 'polylang' ) {
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/polylang/languages',
			data: { languages },
		} );
		return;
	}

	const settings = await requestUtils.rest( {
		path: '/pwmlang/v1/settings',
	} );
	const registered = new Set(
		settings.languages.map( ( record ) => record.code )
	);
	for ( const language of languages.filter(
		( record ) => ! registered.has( record.code )
	) ) {
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwmlang/v1/settings',
			data: {
				action: 'add_language',
				language: {
					code: language.code,
					locale: language.locale,
					name: language.name,
					native_name: language.native_name,
					direction: language.direction,
					flag: language.flag,
					active: language.active,
					position: language.position,
				},
			},
		} );
	}
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwmlang/v1/settings',
		data: { action: 'set_default', code: 'en' },
	} );
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwmlang/v1/settings',
		data: {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode: 'linked',
		},
	} );
}

test.describe( `PressWOW AI multilingual behavior: ${ provider } only`, () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await prepareProvider( requestUtils );
	} );
	test.afterEach( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/reset',
		} );
	} );
	test.afterAll( async ( { requestUtils } ) => {
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/reset',
		} );
	} );

	test( 'selects one provider and resolves records, flags, current, and default language', async ( {
		requestUtils,
	} ) => {
		const status = await requestUtils.rest( {
			path: '/pwai-e2e/v1/multilingual/status',
		} );

		expect( status.provider ).toBe( provider );
		expect( status.default_language ).toBe( 'en' );
		expect( status.current_language ).toBe( 'en' );
		expect( status.functions ).toEqual( {
			polylang: provider === 'polylang',
			presswow_multilanguage: provider === 'presswow-multilanguage',
		} );
		expect( status.languages.map( ( language ) => language.slug ) ).toEqual(
			[ 'en', 'de' ]
		);
		for ( const language of status.languages ) {
			expect( language.name ).not.toBe( '' );
			expect( language.flag_url ).toMatch( /^https?:\/\// );
		}
	} );

	test( 'uses the provider request context for non-default current-language generation', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'English current-context identity' );
		await contextSection( page, 'de' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'German current-context identity' );
		await saveSettings( page );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/ai-responses',
			data: {
				responses: [
					JSON.stringify( {
						value: 'German current-context result',
					} ),
				],
			},
		} );

		const languageHome = await requestUtils.rest( {
			path: '/pwai-e2e/v1/multilingual/language-home?language=de',
		} );
		const response = await page.request.get(
			`${ languageHome.url }${
				languageHome.url.includes( '?' ) ? '&' : '?'
			}pwai_e2e_current_context=1`
		);
		expect( response.ok() ).toBe( true );
		const result = await response.json();

		expect( result.provider ).toBe( provider );
		expect( result.current_language ).toBe( 'de' );
		expect( result.value ).toBe( 'German current-context result' );
		expect( result.system ).toContain( 'German current-context identity' );
		expect( result.system ).toContain( 'Language: de' );
	} );

	test( 'rejects unknown non-empty languages before generation or URL storage', async ( {
		requestUtils,
	} ) => {
		await expect(
			requestUtils.rest( {
				method: 'POST',
				path: '/pwai/v1/generate',
				data: { field: 'identity', language: 'xx' },
			} )
		).rejects.toMatchObject( { code: 'pwai_invalid_language' } );
		await expect(
			requestUtils.rest( {
				method: 'POST',
				path: '/pwai/v1/fetch-urls',
				data: { urls: [ sourceUrl ], language: 'xx' },
			} )
		).rejects.toMatchObject( { code: 'pwai_invalid_language' } );

		const calls = await requestUtils.rest( {
			path: '/pwai-e2e/v1/ai-calls',
		} );
		expect( calls.calls ).toEqual( [] );
		const stored = await getOptions( requestUtils, [
			'options_identity_xx',
			'pwai_url_content_xx',
		] );
		expect( stored.options.options_identity_xx ).toBeNull();
		expect( stored.options.pwai_url_content_xx ).toBeNull();
	} );

	test( 'persists language-specific context, example URLs, and fetched URL content', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'English matrix identity' );
		await contextSection( page, 'de' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'German matrix identity' );
		await saveSettings( page );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);
		await urlSection( page, 'en' )
			.locator( 'input[type="url"]' )
			.first()
			.fill( 'https://example.org/english-source' );
		await urlSection( page, 'de' )
			.locator( 'input[type="url"]' )
			.first()
			.fill( sourceUrl );
		await saveSettings( page );
		await urlSection( page, 'de' )
			.getByRole( 'button', { name: 'Fetch All URLs' } )
			.click();
		await expect(
			urlSection( page, 'de' ).locator( '.pwai-url-status' ).first()
		).toHaveClass( /pwai-url-status--fetched/ );

		const stored = await getOptions( requestUtils, [
			'options_identity_en',
			'options_identity_de',
			'options_example_urls_en',
			'options_example_urls_de',
			'pwai_url_content_de',
		] );
		expect( stored.options.options_identity_en ).toBe(
			'English matrix identity'
		);
		expect( stored.options.options_identity_de ).toBe(
			'German matrix identity'
		);
		expect( stored.options.options_example_urls_en ).toEqual( [
			{ url: 'https://example.org/english-source' },
		] );
		expect( stored.options.options_example_urls_de ).toEqual( [
			{ url: sourceUrl },
		] );
		expect(
			stored.options.pwai_url_content_de[ sourceUrl ].text
		).toContain( 'Real REST fetch content.' );
	} );

	test( 'copies settings, example URLs, and fetched content between languages', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'Copied English identity' );
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="brand_voice"]' )
			.fill( 'Copied English brand voice' );
		await saveSettings( page );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);
		await urlSection( page, 'en' )
			.locator( 'input[type="url"]' )
			.first()
			.fill( sourceUrl );
		await saveSettings( page );
		await urlSection( page, 'en' )
			.getByRole( 'button', { name: 'Fetch All URLs' } )
			.click();
		await expect(
			urlSection( page, 'en' ).locator( '.pwai-url-status' ).first()
		).toHaveClass( /pwai-url-status--fetched/ );

		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/copy-language',
			data: { from_lang: 'en', to_lang: 'de' },
		} );

		const stored = await getOptions( requestUtils, [
			'options_identity_de',
			'options_brand_voice_de',
			'options_example_urls_de',
			'pwai_url_content_de',
		] );
		expect( stored.options.options_identity_de ).toBe(
			'Copied English identity'
		);
		expect( stored.options.options_brand_voice_de ).toBe(
			'Copied English brand voice'
		);
		expect( stored.options.options_example_urls_de ).toEqual( [
			{ url: sourceUrl },
		] );
		expect(
			stored.options.pwai_url_content_de[ sourceUrl ].text
		).toContain( 'Real REST fetch content.' );
	} );

	test( 'uses assigned and default post language for AI context and URL-content generation', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'English post identity' );
		await contextSection( page, 'de' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'German post identity' );
		await saveSettings( page );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);
		await urlSection( page, 'de' )
			.locator( 'input[type="url"]' )
			.first()
			.fill( sourceUrl );
		await saveSettings( page );
		await urlSection( page, 'de' )
			.getByRole( 'button', { name: 'Fetch All URLs' } )
			.click();
		await expect(
			urlSection( page, 'de' ).locator( '.pwai-url-status' ).first()
		).toHaveClass( /pwai-url-status--fetched/ );

		const germanPost = await requestUtils.createPost( {
			status: 'publish',
			title: 'German matrix post',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/multilingual/post-language',
			data: { post_id: germanPost.id, language: 'de' },
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/ai-responses',
			data: {
				responses: [
					JSON.stringify( { value: 'German generated value' } ),
					JSON.stringify( { value: 'English generated value' } ),
				],
			},
		} );

		const germanResult = await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/field-generate',
			data: {
				post_id: germanPost.id,
				template_path:
					'/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
				prompt: 'Generate from the assigned language.',
			},
		} );
		expect( germanResult.value ).toBe( 'German generated value' );

		const fallbackPost = await requestUtils.createPost( {
			status: 'publish',
			title: 'Fallback matrix post',
		} );
		const fallbackResult = await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/field-generate',
			data: {
				post_id: fallbackPost.id,
				template_path:
					'/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
				prompt: 'Generate from the fallback language.',
			},
		} );
		expect( fallbackResult.value ).toBe( 'English generated value' );

		const calls = await requestUtils.rest( {
			path: '/pwai-e2e/v1/ai-calls',
		} );
		expect( calls.calls ).toHaveLength( 2 );
		expect( calls.calls[ 0 ].system ).toContain( 'German post identity' );
		expect( calls.calls[ 0 ].system ).toContain( 'Language: de' );
		expect( calls.calls[ 0 ].user ).toContain( 'Real REST fetch content.' );
		expect( calls.calls[ 1 ].system ).toContain( 'English post identity' );
		expect( calls.calls[ 1 ].system ).toContain( 'Language: en' );

		const status = await requestUtils.rest( {
			path: `/pwai-e2e/v1/multilingual/status?post_id=${ germanPost.id }`,
		} );
		expect( status.post_language ).toBe( 'de' );
	} );
} );
