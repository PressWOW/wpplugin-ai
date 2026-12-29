/**
 * PressWOW AI admin E2E tests.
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
	setSettings,
	urlSection,
} = require( './helpers' );

test.describe( 'PressWOW AI admin settings', () => {
	let assertClean;

	test.beforeAll( async ( { requestUtils } ) => {
		await requestUtils.activatePlugin( 'presswow-ai' );
	} );

	test.beforeEach( async ( { page, requestUtils } ) => {
		assertClean = attachErrorGuards( page );
		await resetE2EState( requestUtils );
	} );

	test.afterEach( async () => {
		assertClean();
	} );

	test( 'renders provider, context, and URL settings tabs with configured Core AI models', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwai-settings' );

		await expect(
			page.locator( '.pwai-settings a[href*="options-connectors.php"]' )
		).toBeVisible();
		await expect( page.locator( '#pwai-ai-provider' ) ).toContainText(
			'PressWOW E2E Provider'
		);
		await expect( page.locator( '#pwai-ai-model' ) ).toContainText(
			'E2E Fast Model'
		);

		await page.locator( '.nav-tab-wrapper a[href*="tab=context"]' ).click();
		await expect( page ).toHaveURL( /tab=context/ );
		await expect(
			contextSection( page ).locator( 'textarea[data-field="audience"]' )
		).toBeVisible();
		await expect(
			contextSection( page ).locator( 'textarea[data-field="identity"]' )
		).toBeVisible();

		await page.locator( '.nav-tab-wrapper a[href*="tab=urls"]' ).click();
		await expect( page ).toHaveURL( /tab=urls/ );
		await expect(
			urlSection( page ).locator( '.pwai-url-row input[type="url"]' )
		).toBeVisible();
		await expect( page.locator( '.pwai-url-add' ) ).toBeVisible();
		await expect( page.locator( '.pwai-fetch-all-btn' ) ).toBeVisible();
	} );

	test( 'persists context fields through the native WordPress settings form', async ( {
		page,
		admin,
	} ) => {
		const suffix = Date.now().toString();
		const audience = `E2E audience ${ suffix }`;
		const identity = `E2E identity ${ suffix }`;
		const brandVoice = `E2E brand voice ${ suffix }`;

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);

		const section = contextSection( page );
		await section
			.locator( 'textarea[data-field="audience"]' )
			.fill( audience );
		await section
			.locator( 'textarea[data-field="identity"]' )
			.fill( identity );
		await section
			.locator( 'textarea[data-field="brand_voice"]' )
			.fill( brandVoice );

		await saveSettings( page );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);
		await expect(
			contextSection( page ).locator( 'textarea[data-field="audience"]' )
		).toHaveValue( audience );
		await expect(
			contextSection( page ).locator( 'textarea[data-field="identity"]' )
		).toHaveValue( identity );
		await expect(
			contextSection( page ).locator(
				'textarea[data-field="brand_voice"]'
			)
		).toHaveValue( brandVoice );
	} );

	test( 'persists provider and model selections and warns for unavailable saved choices', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwai-settings' );

		await page.locator( '#pwai-ai-provider' ).selectOption( 'pwai-e2e' );
		await page.locator( '#pwai-ai-model' ).selectOption( 'e2e-careful' );
		await saveSettings( page );

		await admin.visitAdminPage( 'options-general.php?page=pwai-settings' );
		await expect( page.locator( '#pwai-ai-provider' ) ).toHaveValue(
			'pwai-e2e'
		);
		await expect( page.locator( '#pwai-ai-model' ) ).toHaveValue(
			'e2e-careful'
		);

		await setSettings( requestUtils, {
			ai_provider: 'missing-provider',
			ai_model: 'missing-model',
		} );

		await admin.visitAdminPage( 'options-general.php?page=pwai-settings' );
		await expect( page.locator( '#pwai-ai-provider' ) ).toHaveValue(
			'missing-provider'
		);
		await expect( page.locator( '#pwai-ai-model' ) ).toHaveValue(
			'missing-model'
		);
		await expect( page.locator( '.pwai-model-warning' ) ).toHaveCount( 2 );
		await expect(
			page.locator( '.pwai-model-warning' ).first()
		).toHaveClass( /notice-warning/ );
	} );

	test( 'generates one context field and all context fields through REST without sampling params', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		// e2e-no-sampling rejects temperature with HTTP 400 (mirrors Claude Opus 4.7/4.8).
		await setSettings( requestUtils, {
			ai_provider: 'pwai-e2e',
			ai_model: 'e2e-no-sampling',
		} );
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'Generated single audience' } ),
		] );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=context'
		);

		const section = contextSection( page );
		const audienceField = section.locator(
			'textarea[data-field="audience"]'
		);
		await audienceField.fill( 'Previous audience' );
		await section
			.locator(
				'.pwai-lang-field:has(textarea[data-field="audience"]) .pwai-generate-btn'
			)
			.click();
		await expect( audienceField ).toHaveValue(
			'Generated single audience'
		);
		await section.locator( '.pwai-undo-link' ).click();
		await expect( audienceField ).toHaveValue( 'Previous audience' );

		const singleCalls = await requestUtils.rest( {
			path: '/pwai-test/v1/ai-calls',
		} );
		expect( singleCalls.calls ).toHaveLength( 1 );
		expect( singleCalls.calls[ 0 ].model ).toBe( 'e2e-no-sampling' );
		expect( singleCalls.calls[ 0 ].temperature_called ).toBe( false );
		expect( singleCalls.calls[ 0 ].temperature ).toBeNull();

		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'All audience' } ),
			JSON.stringify( { value: 'All identity' } ),
			JSON.stringify( { value: 'All brand voice' } ),
			JSON.stringify( { value: 'All key terms' } ),
			JSON.stringify( { value: 'All offerings' } ),
			JSON.stringify( { value: 'All anti voice' } ),
		] );
		await section.locator( '.pwai-generate-all-btn' ).click();

		for ( const [ field, expected ] of Object.entries( {
			audience: 'All audience',
			identity: 'All identity',
			brand_voice: 'All brand voice',
			key_terms: 'All key terms',
			offerings: 'All offerings',
			anti_voice: 'All anti voice',
		} ) ) {
			await expect(
				section.locator( `textarea[data-field="${ field }"]` )
			).toHaveValue( expected );
		}

		const bulkCalls = await requestUtils.rest( {
			path: '/pwai-test/v1/ai-calls',
		} );
		expect( bulkCalls.calls ).toHaveLength( 6 );
	} );

	test( 'fetches URL content through WordPress REST and persists the preview after reload', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);

		const section = urlSection( page );
		const rows = section.locator( '.pwai-url-row' );
		await expect( rows ).toHaveCount( 1 );

		await rows
			.first()
			.locator( 'input[type="url"]' )
			.fill( 'https://example.org/presswow-ai-real-fetch' );
		await saveSettings( page );

		await section.locator( '.pwai-fetch-all-btn' ).click();
		await expect( rows.first().locator( '.pwai-url-status' ) ).toHaveClass(
			/pwai-url-status--fetched/
		);
		await expect( rows.first().locator( '.pwai-url-status' ) ).toHaveClass(
			/notice-success/
		);

		await rows.first().locator( '.pwai-url-preview__toggle' ).click();
		await expect(
			rows.first().locator( '.pwai-url-preview__text' )
		).toBeVisible();
		await expect(
			rows.first().locator( '.pwai-url-preview__text' )
		).toHaveValue( /Real REST fetch content\./ );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);
		const reloadedRow = urlSection( page )
			.locator( '.pwai-url-row' )
			.first();
		await expect( reloadedRow.locator( 'input[type="url"]' ) ).toHaveValue(
			'https://example.org/presswow-ai-real-fetch'
		);
		await reloadedRow.locator( '.pwai-url-preview__toggle' ).click();
		await expect(
			reloadedRow.locator( '.pwai-url-preview__text' )
		).toHaveValue( /Real REST fetch content\./ );
	} );

	test( 'updates the WordPress Quick Edit title field through the shared field button', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'Generated Quick Edit Title' } ),
		] );
		const post = await requestUtils.createPost( {
			status: 'publish',
			title: 'Quick Edit Original',
			content: 'Quick edit body.',
		} );

		await admin.visitAdminPage( 'edit.php' );
		const postRow = page.locator( `#post-${ post.id }` );
		await postRow.hover();
		await postRow.locator( 'button.editinline' ).click();

		const editRow = page.locator( `#edit-${ post.id }` );
		await expect( editRow ).toBeVisible();
		await expect( editRow.locator( '.pwai-field-btn' ) ).toHaveAttribute(
			'data-pwai-post-id',
			String( post.id )
		);

		await editRow.locator( '.pwai-field-btn' ).click();
		await expect(
			editRow.locator( 'input[name="post_title"]' )
		).toHaveValue( 'Generated Quick Edit Title' );
		await expect(
			editRow.locator( '.pwai-field-btn .dashicons' )
		).toHaveClass( /dashicons-star-filled/ );

		await editRow.locator( 'button.save' ).click();
		await expect( editRow ).toBeHidden();
		await admin.visitAdminPage( 'edit.php' );
		await expect(
			page.locator( `#post-${ post.id } .row-title` )
		).toHaveText( 'Generated Quick Edit Title' );
	} );

	test( 'exposes the Gutenberg field button component and runs generation through apiFetch', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'Generated Gutenberg Value' } ),
		] );
		const post = await requestUtils.createPost( {
			status: 'draft',
			title: 'Gutenberg AI Button',
			content: 'Gutenberg content.',
		} );

		await admin.visitAdminPage( `post.php?post=${ post.id }&action=edit` );
		await page.waitForFunction( () =>
			Boolean( window.pwai?.FieldButton && window.wp?.element )
		);
		await page.keyboard.press( 'Escape' );

		await page.evaluate( ( postId ) => {
			const container = document.createElement( 'div' );
			container.id = 'pwai-e2e-gutenberg-button';
			container.style.position = 'fixed';
			container.style.top = '48px';
			container.style.right = '24px';
			container.style.zIndex = '999999';
			document.body.appendChild( container );

			const element = window.wp.element.createElement(
				window.pwai.FieldButton,
				{
					postId,
					prompt: 'Generate a Gutenberg field value.',
					onGenerated: ( value ) => {
						window.__pwaiGeneratedValue = value;
					},
				}
			);

			window.wp.element.createRoot( container ).render( element );
		}, post.id );

		await page
			.locator( '#pwai-e2e-gutenberg-button .pwai-gutenberg-btn' )
			.click();
		await expect
			.poll( () =>
				page.evaluate( () => window.__pwaiGeneratedValue || '' )
			)
			.toBe( 'Generated Gutenberg Value' );
	} );
} );
