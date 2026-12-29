/**
 * PressWOW Multi-Language E2E behavior contract (linked and integrated modes).
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	attachErrorGuards,
	contextSection,
	resetE2EState,
	saveSettings,
	setAIResponses,
	urlSection,
} = require( './helpers' );

const SOURCE_URL = 'https://example.org/presswow-ai-real-fetch';
const LANGUAGES = [
	{
		code: 'en',
		locale: 'en_US',
		name: 'English',
		native_name: 'English',
		direction: 'ltr',
		flag: 'en',
		active: true,
		position: 0,
	},
	{
		code: 'de',
		locale: 'de_DE',
		name: 'German',
		native_name: 'Deutsch',
		direction: 'ltr',
		flag: 'de',
		active: true,
		position: 1,
	},
];

async function setPostMode( requestUtils, mode ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwmlang/v1/settings',
		data: {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode,
		},
	} );
}

async function getOptions( requestUtils, keys ) {
	const query = keys
		.map( ( key ) => `keys[]=${ encodeURIComponent( key ) }` )
		.join( '&' );

	return requestUtils.rest( { path: `/pwai-test/v1/options?${ query }` } );
}

test.describe( 'PressWOW AI multilingual behavior (presswow-multilanguage)', () => {
	let assertClean;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-ai' );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-test/v1/plugins/activate',
			data: {
				plugin: 'presswow-multilanguage/presswow-multilanguage.php',
			},
		} );

		const settings = await requestUtils.rest( {
			path: '/pwmlang/v1/settings',
		} );
		const registered = new Set(
			settings.languages.map( ( record ) => record.code )
		);
		for ( const language of LANGUAGES.filter(
			( record ) => ! registered.has( record.code )
		) ) {
			await requestUtils.rest( {
				method: 'POST',
				path: '/pwmlang/v1/settings',
				data: { action: 'add_language', language },
			} );
		}
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwmlang/v1/settings',
			data: { action: 'set_default', code: 'en' },
		} );
	} );

	test.beforeEach( async ( { page, requestUtils } ) => {
		assertClean = attachErrorGuards( page );
		await resetE2EState( requestUtils );
		await setPostMode( requestUtils, 'linked' );
	} );

	test.afterEach( async ( { requestUtils } ) => {
		await resetE2EState( requestUtils );
		assertClean();
	} );

	test( 'resolves provider status, language records, flags, and rejects unknown languages', async ( {
		requestUtils,
	} ) => {
		const status = await requestUtils.rest( {
			path: '/pwai-test/v1/multilingual/status',
		} );

		expect( status.provider ).toBe( 'presswow-multilanguage' );
		expect( status.pwmlang_active ).toBe( true );
		expect( status.default_language ).toBe( 'en' );
		expect( status.current_language ).toBe( 'en' );
		expect( status.languages.map( ( lang ) => lang.slug ) ).toEqual( [
			'en',
			'de',
		] );
		for ( const lang of status.languages ) {
			expect( lang.name ).not.toBe( '' );
			expect( lang.flag_url ).toMatch( /^https?:\/\// );
		}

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
				data: { urls: [ SOURCE_URL ], language: 'xx' },
			} )
		).rejects.toMatchObject( { code: 'pwai_invalid_language' } );

		const calls = await requestUtils.rest( {
			path: '/pwai-test/v1/ai-calls',
		} );
		expect( calls.calls ).toEqual( [] );
		const stored = await getOptions( requestUtils, [
			'options_identity_xx',
			'pwai_url_content_xx',
		] );
		expect( stored.options.options_identity_xx ).toBeNull();
		expect( stored.options.pwai_url_content_xx ).toBeNull();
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
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'German current-context result' } ),
		] );

		const languageHome = await requestUtils.rest( {
			path: '/pwai-test/v1/multilingual/language-home?language=de',
		} );
		const sep = languageHome.url.includes( '?' ) ? '&' : '?';
		const response = await page.request.get(
			`${ languageHome.url }${ sep }pwai_e2e_current_context=1`
		);
		expect( response.ok() ).toBe( true );
		const result = await response.json();

		expect( result.provider ).toBe( 'presswow-multilanguage' );
		expect( result.current_language ).toBe( 'de' );
		expect( result.value ).toBe( 'German current-context result' );
		expect( result.system ).toContain( 'German current-context identity' );
		expect( result.system ).toContain( 'Language: de' );
	} );

	test( 'persists per-language context, URLs, fetched content, and copies between languages', async ( {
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
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="brand_voice"]' )
			.fill( 'English matrix voice' );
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
			.fill( SOURCE_URL );
		await urlSection( page, 'de' )
			.locator( 'input[type="url"]' )
			.first()
			.fill( 'https://example.org/german-source' );
		await saveSettings( page );

		await urlSection( page, 'en' ).locator( '.pwai-fetch-all-btn' ).click();
		await expect(
			urlSection( page, 'en' ).locator( '.pwai-url-status' ).first()
		).toHaveClass( /pwai-url-status--fetched/ );

		const beforeCopy = await getOptions( requestUtils, [
			'options_identity_en',
			'options_identity_de',
			'options_example_urls_en',
			'options_example_urls_de',
			'pwai_url_content_en',
		] );
		expect( beforeCopy.options.options_identity_en ).toBe(
			'English matrix identity'
		);
		expect( beforeCopy.options.options_identity_de ).toBe(
			'German matrix identity'
		);
		expect( beforeCopy.options.options_example_urls_en ).toEqual( [
			{ url: SOURCE_URL },
		] );
		expect( beforeCopy.options.options_example_urls_de ).toEqual( [
			{ url: 'https://example.org/german-source' },
		] );
		expect(
			beforeCopy.options.pwai_url_content_en[ SOURCE_URL ].text
		).toContain( 'Real REST fetch content.' );

		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/copy-language',
			data: { from_lang: 'en', to_lang: 'de' },
		} );

		const afterCopy = await getOptions( requestUtils, [
			'options_identity_de',
			'options_brand_voice_de',
			'options_example_urls_de',
			'pwai_url_content_de',
		] );
		expect( afterCopy.options.options_identity_de ).toBe(
			'English matrix identity'
		);
		expect( afterCopy.options.options_brand_voice_de ).toBe(
			'English matrix voice'
		);
		expect( afterCopy.options.options_example_urls_de ).toEqual( [
			{ url: SOURCE_URL },
		] );
		expect(
			afterCopy.options.pwai_url_content_de[ SOURCE_URL ].text
		).toContain( 'Real REST fetch content.' );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await expect(
			contextSection( page, 'de' ).locator(
				'textarea[data-field="identity"]'
			)
		).toHaveValue( 'English matrix identity' );

		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'Browser generated German identity' } ),
		] );
		await contextSection( page, 'de' )
			.locator(
				'.pwai-lang-field:has(textarea[data-field="identity"]) .pwai-generate-btn'
			)
			.click();
		await expect(
			contextSection( page, 'de' ).locator(
				'textarea[data-field="identity"]'
			)
		).toHaveValue( 'Browser generated German identity' );
		await expect(
			contextSection( page, 'en' ).locator(
				'textarea[data-field="identity"]'
			)
		).toHaveValue( 'English matrix identity' );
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
			.fill( SOURCE_URL );
		await saveSettings( page );
		await urlSection( page, 'de' ).locator( '.pwai-fetch-all-btn' ).click();
		await expect(
			urlSection( page, 'de' ).locator( '.pwai-url-status' ).first()
		).toHaveClass( /pwai-url-status--fetched/ );

		const germanPost = await requestUtils.createPost( {
			status: 'publish',
			title: 'German matrix post',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-test/v1/multilingual/post-language',
			data: { post_id: germanPost.id, language: 'de' },
		} );
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'German generated value' } ),
			JSON.stringify( { value: 'English generated value' } ),
		] );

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
			path: '/pwai-test/v1/ai-calls',
		} );
		expect( calls.calls ).toHaveLength( 2 );
		expect( calls.calls[ 0 ].system ).toContain( 'German post identity' );
		expect( calls.calls[ 0 ].system ).toContain( 'Language: de' );
		expect( calls.calls[ 0 ].user ).toContain( 'Real REST fetch content.' );
		expect( calls.calls[ 1 ].system ).toContain( 'English post identity' );
		expect( calls.calls[ 1 ].system ).toContain( 'Language: en' );

		const status = await requestUtils.rest( {
			path: `/pwai-test/v1/multilingual/status?post_id=${ germanPost.id }`,
		} );
		expect( status.post_language ).toBe( 'de' );
	} );

	test( 'integrated mode uses language-specific AI settings without inventing translation siblings', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await setPostMode( requestUtils, 'integrated' );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'Integrated English identity' );
		await contextSection( page, 'de' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'Integrated German identity' );
		await saveSettings( page );

		const post = await requestUtils.createPost( {
			status: 'publish',
			title: 'One integrated post',
		} );
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'German explicit result' } ),
			JSON.stringify( { value: 'English default result' } ),
		] );

		const explicit = await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/field-generate?pwai_lang=de',
			data: {
				post_id: post.id,
				template_path:
					'/plugins/presswow-ai/tests/fixtures/multilingual-ai-context',
				prompt: 'Generate in explicit integrated context.',
			},
		} );
		expect( explicit.value ).toBe( 'German explicit result' );

		const fallback = await requestUtils.rest( {
			method: 'POST',
			path: '/pwai/v1/field-generate',
			data: {
				post_id: post.id,
				template: 'post-context',
				prompt: 'Generate in integrated mode.',
			},
		} );
		expect( fallback.value ).toBe( 'English default result' );

		const calls = await requestUtils.rest( {
			path: '/pwai-test/v1/ai-calls',
		} );
		expect( calls.calls[ 0 ].system ).toContain(
			'Integrated German identity'
		);
		expect( calls.calls[ 1 ].system ).toContain(
			'Integrated English identity'
		);

		const status = await requestUtils.rest( {
			path: `/pwai-test/v1/multilingual/status?post_id=${ post.id }`,
		} );
		expect( status.provider ).toBe( 'presswow-multilanguage' );
		expect( status.post_type_mode ).toBe( 'integrated' );
		expect( status.post_language ).toBe( '' );
		expect( status.post_translations ).toEqual( [] );

		const posts = await requestUtils.rest( {
			path: '/wp/v2/posts?context=edit&per_page=100',
		} );
		expect( posts.map( ( item ) => item.id ) ).toEqual( [ post.id ] );
	} );
} );
