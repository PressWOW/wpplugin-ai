/**
 * PressWOW AI admin E2E tests.
 *
 * @package
 */

const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );

const POLYLANG_PLUGIN = 'polylang/polylang.php';

async function resetE2EState( requestUtils ) {
	await requestUtils.activatePlugin( 'presswow-ai' );
	await requestUtils.rest( { method: 'POST', path: '/pwai-e2e/v1/reset' } );
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-e2e/v1/plugins/deactivate',
		data: { plugin: POLYLANG_PLUGIN },
	} );
	await requestUtils.deleteAllPosts();
}

async function setAIResponses( requestUtils, responses ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-e2e/v1/ai-responses',
		data: { responses },
	} );
}

async function setSettings( requestUtils, settings ) {
	await requestUtils.rest( {
		method: 'POST',
		path: '/pwai-e2e/v1/settings',
		data: { settings },
	} );
}

async function saveSettings( page ) {
	await Promise.all( [
		page.waitForURL( /settings-updated=true/ ),
		page.getByRole( 'button', { name: 'Save Settings' } ).click(),
	] );
	await expect( page.getByText( 'Settings saved.' ) ).toBeVisible();
}

function contextSection( page, language = '' ) {
	return page.locator( `.pwai-context-section[data-lang="${ language }"]` );
}

function urlSection( page, language = '' ) {
	return page.locator( `.pwai-url-section[data-lang="${ language }"]` );
}

async function setAdminColorScheme( page, admin, scheme ) {
	await admin.visitAdminPage( 'profile.php' );
	await page.locator( `#admin_color_${ scheme }` ).check();
	await Promise.all( [
		page.waitForURL( /profile.php/ ),
		page.locator( '#submit' ).click(),
	] );
}

test.describe( 'PressWOW AI admin settings', () => {
	test.beforeEach( async ( { requestUtils } ) => {
		await resetE2EState( requestUtils );
	} );

	test( 'renders provider, context, and URL settings tabs with configured Core AI models', async ( {
		page,
		admin,
	} ) => {
		await admin.visitAdminPage( 'options-general.php?page=pwai-settings' );

		await expect(
			page.getByRole( 'heading', { name: 'AI Settings' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'heading', { name: 'AI Providers' } )
		).toBeVisible();
		await expect(
			page.getByText( 'Open WordPress Connectors' )
		).toBeVisible();
		await expect( page.locator( '#pwai-ai-provider' ) ).toContainText(
			'PressWOW E2E Provider'
		);
		await expect( page.locator( '#pwai-ai-model' ) ).toContainText(
			'E2E Fast Model'
		);

		await page.getByRole( 'link', { name: 'AI Context' } ).click();
		await expect( page ).toHaveURL( /tab=context/ );
		await expect(
			page.getByRole( 'heading', { name: 'AI Context' } )
		).toBeVisible();
		await expect(
			contextSection( page ).locator( 'textarea[data-field="audience"]' )
		).toBeVisible();
		await expect(
			contextSection( page ).locator( 'textarea[data-field="identity"]' )
		).toBeVisible();

		await page.getByRole( 'link', { name: 'Example URLs' } ).click();
		await expect( page ).toHaveURL( /tab=urls/ );
		await expect(
			page.getByRole( 'heading', { name: 'Example URLs' } )
		).toBeVisible();
		await expect(
			urlSection( page ).locator( '.pwai-url-row input[type="url"]' )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Add URL' } )
		).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Fetch All URLs' } )
		).toBeVisible();
	} );

	test( 'derives native controls and progress colors from Fresh and Midnight', async ( {
		page,
		admin,
	} ) => {
		try {
			for ( const scheme of [ 'fresh', 'midnight' ] ) {
				await setAdminColorScheme( page, admin, scheme );
				await admin.visitAdminPage(
					'options-general.php?page=pwai-settings&tab=context'
				);

				await page.evaluate( () => {
					const sample = document.createElement( 'div' );
					sample.className = 'pwai-progress';
					sample.innerHTML = [
						'<div class="pwai-progress__bar"><div class="pwai-progress__fill"></div></div>',
						'<span id="pwai-expected-fill" style="background:var(--wp-admin-theme-color)"></span>',
						'<span id="pwai-expected-track" style="background:rgba(var(--wp-admin-theme-color--rgb),0.12)"></span>',
					].join( '' );
					document
						.querySelector( '.pwai-tab-panel' )
						.appendChild( sample );
				} );

				const colors = await page.evaluate( () => ( {
					fill: window.getComputedStyle(
						document.querySelector( '.pwai-progress__fill' )
					).backgroundColor,
					track: window.getComputedStyle(
						document.querySelector( '.pwai-progress__bar' )
					).backgroundColor,
					expectedFill: window.getComputedStyle(
						document.querySelector( '#pwai-expected-fill' )
					).backgroundColor,
					expectedTrack: window.getComputedStyle(
						document.querySelector( '#pwai-expected-track' )
					).backgroundColor,
				} ) );

				expect( colors.fill ).toBe( colors.expectedFill );
				expect( colors.track ).toBe( colors.expectedTrack );
			}
		} finally {
			await setAdminColorScheme( page, admin, 'fresh' );
		}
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

		await expect(
			section.locator( 'textarea[data-field="audience"]' )
		).toHaveValue( audience );
		await expect(
			section.locator( 'textarea[data-field="identity"]' )
		).toHaveValue( identity );
		await expect(
			section.locator( 'textarea[data-field="brand_voice"]' )
		).toHaveValue( brandVoice );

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
		await expect( page.locator( '#pwai-ai-provider' ) ).toContainText(
			'missing-provider - unavailable'
		);
		await expect(
			page.getByText( 'This saved provider is no longer available.' )
		).toBeVisible();
		await expect(
			page.locator( '.pwai-model-warning' ).first()
		).toHaveClass( /notice-warning/ );
		await expect( page.locator( '#pwai-ai-model' ) ).toContainText(
			'missing-model - unavailable'
		);
	} );

	test( 'generates one context field and all context fields through the real REST route', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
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

		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'All audience' } ),
			JSON.stringify( { value: 'All identity' } ),
			JSON.stringify( { value: 'All brand voice' } ),
			JSON.stringify( { value: 'All key terms' } ),
			JSON.stringify( { value: 'All offerings' } ),
			JSON.stringify( { value: 'All anti voice' } ),
		] );
		await section
			.getByRole( 'button', { name: 'Generate All Context' } )
			.click();

		await expect(
			section.locator( 'textarea[data-field="audience"]' )
		).toHaveValue( 'All audience' );
		await expect(
			section.locator( 'textarea[data-field="identity"]' )
		).toHaveValue( 'All identity' );
		await expect(
			section.locator( 'textarea[data-field="brand_voice"]' )
		).toHaveValue( 'All brand voice' );
		await expect(
			section.locator( 'textarea[data-field="key_terms"]' )
		).toHaveValue( 'All key terms' );
		await expect(
			section.locator( 'textarea[data-field="offerings"]' )
		).toHaveValue( 'All offerings' );
		await expect(
			section.locator( 'textarea[data-field="anti_voice"]' )
		).toHaveValue( 'All anti voice' );

		const calls = await requestUtils.rest( {
			path: '/pwai-e2e/v1/ai-calls',
		} );
		expect( calls.calls ).toHaveLength( 6 );
		expect( calls.calls[ 0 ].provider ).toBe( '' );
	} );

	test( 'generates without sending sampling parameters for a model that rejects temperature', async ( {
		page,
		admin,
		requestUtils,
	} ) => {
		// e2e-no-sampling mirrors Claude Opus 4.7/4.8 + Fable 5: the provider
		// rejects `temperature` for it with HTTP 400. Generation must therefore
		// succeed only when no sampling parameter is sent.
		await setSettings( requestUtils, {
			ai_provider: 'pwai-e2e',
			ai_model: 'e2e-no-sampling',
		} );
		await setAIResponses( requestUtils, [
			JSON.stringify( { value: 'No-sampling generated audience' } ),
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
			'No-sampling generated audience'
		);

		const calls = await requestUtils.rest( {
			path: '/pwai-e2e/v1/ai-calls',
		} );
		expect( calls.calls ).toHaveLength( 1 );
		expect( calls.calls[ 0 ].model ).toBe( 'e2e-no-sampling' );
		expect( calls.calls[ 0 ].temperature_called ).toBe( false );
		expect( calls.calls[ 0 ].temperature ).toBeNull();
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

		await page.getByRole( 'button', { name: 'Fetch All URLs' } ).click();
		await expect( rows.first().locator( '.pwai-url-status' ) ).toHaveClass(
			/pwai-url-status--fetched/
		);
		await expect( rows.first().locator( '.pwai-url-status' ) ).toHaveClass(
			/notice-success/
		);

		await rows.first().getByRole( 'link', { name: 'Preview' } ).click();
		await expect(
			rows.first().locator( '.pwai-url-preview__text' )
		).toHaveValue( /Real REST fetch content\./ );

		await admin.visitAdminPage(
			'options-general.php?page=pwai-settings&tab=urls'
		);
		await expect(
			urlSection( page )
				.locator( '.pwai-url-row input[type="url"]' )
				.first()
		).toHaveValue( 'https://example.org/presswow-ai-real-fetch' );
		await urlSection( page )
			.locator( '.pwai-url-row' )
			.first()
			.getByRole( 'link', { name: 'Preview' } )
			.click();
		await expect(
			urlSection( page ).locator( '.pwai-url-preview__text' ).first()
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

		await page.evaluate(
			( postId ) => window.inlineEditPost.edit( postId ),
			post.id
		);

		const editRow = page.locator( `#edit-${ post.id }` );
		await expect( editRow ).toBeVisible();
		await expect( editRow.locator( '.pwai-field-btn' ) ).toHaveAttribute(
			'data-pwai-post-id',
			String( post.id )
		);
		await expect( editRow.locator( '.pwai-field-btn' ) ).toHaveClass(
			/button-secondary/
		);
		const quickEditIcon = editRow.locator( '.pwai-field-btn .dashicons' );
		await expect( quickEditIcon ).toHaveClass( /dashicons-star-filled/ );
		await expect( quickEditIcon ).not.toHaveClass(
			/dashicons-admin-generic/
		);

		await editRow.locator( '.pwai-field-btn' ).click();
		await expect(
			editRow.locator( 'input[name="post_title"]' )
		).toHaveValue( 'Generated Quick Edit Title' );
		await expect( quickEditIcon ).toHaveClass( /dashicons-star-filled/ );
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

			if ( window.wp.element.createRoot ) {
				window.wp.element.createRoot( container ).render( element );
				return;
			}

			window.wp.element.render( element, container );
		}, post.id );

		await page
			.locator( '#pwai-e2e-gutenberg-button .pwai-gutenberg-btn' )
			.dispatchEvent( 'click' );
		await expect
			.poll( () =>
				page.evaluate( () => window.__pwaiGeneratedValue || '' )
			)
			.toBe( 'Generated Gutenberg Value' );
	} );
} );
