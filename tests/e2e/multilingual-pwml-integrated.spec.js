/**
 * PressWOW Multi-Language integrated-mode compatibility.
 *
 * Integrated mode has no Polylang equivalent, so this scenario is additive to
 * the shared provider matrix rather than pretending both products model it.
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const languages = [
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

function contextSection( page, language ) {
	return page.locator( `.pwai-context-section[data-lang="${ language }"]` );
}

async function configureIntegratedProvider( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-ai' );
	await requestUtils.rest( { method: 'POST', path: '/pwai-e2e/v1/reset' } );
	await requestUtils.deleteAllPosts();
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-e2e/v1/plugins/activate',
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
	for ( const language of languages.filter(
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
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwmlang/v1/settings',
		data: {
			action: 'set_post_type_mode',
			object_type: 'post',
			mode: 'integrated',
		},
	} );
}

test.describe( 'PressWOW Multi-Language integrated mode', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await configureIntegratedProvider( requestUtils );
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

	test( 'uses language-specific AI settings without inventing translation siblings', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await contextSection( page, 'en' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'Integrated English identity' );
		await contextSection( page, 'de' )
			.locator( 'textarea[data-field="identity"]' )
			.fill( 'Integrated German identity' );
		await Promise.all( [
			page.waitForURL( /settings-updated=true/ ),
			page.getByRole( 'button', { name: 'Save Settings' } ).click(),
		] );

		const post = await requestUtils.createPost( {
			status: 'publish',
			title: 'One integrated post',
		} );
		await requestUtils.rest( {
			method: 'POST',
			path: '/pwai-e2e/v1/ai-responses',
			data: {
				responses: [
					JSON.stringify( { value: 'German explicit result' } ),
					JSON.stringify( { value: 'English default result' } ),
				],
			},
		} );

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
			path: '/pwai-e2e/v1/ai-calls',
		} );
		expect( calls.calls[ 0 ].system ).toContain(
			'Integrated German identity'
		);
		expect( calls.calls[ 1 ].system ).toContain(
			'Integrated English identity'
		);

		const status = await requestUtils.rest( {
			path: `/pwai-e2e/v1/multilingual/status?post_id=${ post.id }`,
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
