const {
	cleanupScriptControllers,
	createDeferredFetch,
	flushPromises,
	loadPluginScript,
} = require( './script-loader' );

function setAdminConfig() {
	window.pwaiAdmin = {
		restUrl: '/wp-json/pwai/v1/',
		nonce: 'nonce-value',
		urlContent: { '': {} },
		fields: [ 'audience', 'identity' ],
		i18n: {
			error: 'Generation failed: ',
			generateAll: 'Generate All Context',
			generating: 'Generating...',
			undo: 'Undo',
			noContent: 'No content was generated.',
			removeUrl: 'Remove',
			progressAnalyzing: 'Analyzing content with AI...',
			progressGenerating: 'Generating context fields...',
			progressAlmost: 'Almost done...',
			fetching: 'Fetching...',
			notFetched: 'Not fetched',
			showPreview: 'Preview',
			hidePreview: 'Hide',
		},
	};
}

describe( 'PressWOW AI admin settings script (vanilla ES)', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		jest.spyOn( Date, 'now' ).mockReturnValue( 1_700_000_000_000 );
		setAdminConfig();
	} );

	afterEach( () => {
		cleanupScriptControllers();
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete window.pwaiAdmin;
		delete global.fetch;
		document.body.innerHTML = '';
	} );

	it( 'filters model options to the selected provider and resets hidden selections', () => {
		document.body.innerHTML = `
			<select id="pwai-ai-provider">
				<option value="">Use default</option>
				<option value="openai">OpenAI</option>
				<option value="google">Google</option>
			</select>
			<select id="pwai-ai-model">
				<option value="" data-provider="">Use provider default</option>
				<option value="gpt-4.1" data-provider="openai">GPT 4.1</option>
				<option value="gemini-pro" data-provider="google">Gemini Pro</option>
			</select>
		`;
		const provider = document.getElementById( 'pwai-ai-provider' );
		const model = document.getElementById( 'pwai-ai-model' );
		model.value = 'gemini-pro';

		loadPluginScript( 'assets/js/pwai-admin.js' );

		provider.value = 'openai';
		provider.dispatchEvent( new Event( 'change', { bubbles: true } ) );

		expect( model.querySelector( 'option[value="gpt-4.1"]' ).hidden ).toBe(
			false
		);
		expect(
			model.querySelector( 'option[value="gemini-pro"]' ).hidden
		).toBe( true );
		expect( model.value ).toBe( '' );
	} );

	it( 'adds URL rows and keeps one empty row after removing the last URL', () => {
		document.body.innerHTML = `
			<div class="pwai-url-section">
				<div class="pwai-url-list" data-name-prefix="pwai_settings[example_urls]">
					<div class="pwai-url-row">
						<div class="pwai-url-row__inputs">
							<input type="url" class="regular-text" name="pwai_settings[example_urls][]" value="https://example.org/old" />
							<button type="button" class="button pwai-url-remove">Remove</button>
						</div>
					</div>
				</div>
				<button type="button" class="button pwai-url-add">Add URL</button>
			</div>
		`;

		loadPluginScript( 'assets/js/pwai-admin.js' );

		document.querySelector( '.pwai-url-add' ).click();

		const rows = document.querySelectorAll( '.pwai-url-row' );
		expect( rows ).toHaveLength( 2 );
		expect(
			rows[ 1 ].querySelector( 'input' ).getAttribute( 'name' )
		).toBe( 'pwai_settings[example_urls][]' );
		const pendingStatus = rows[ 1 ].querySelector( '.pwai-url-status' );
		expect( pendingStatus.classList.contains( 'notice' ) ).toBe( true );
		expect( pendingStatus.classList.contains( 'notice-info' ) ).toBe(
			true
		);
		expect( pendingStatus.classList.contains( 'inline' ) ).toBe( true );

		document.querySelector( '.pwai-url-remove' ).click();
		document.querySelector( '.pwai-url-remove' ).click();

		const remaining = document.querySelectorAll( '.pwai-url-row' );
		expect( remaining ).toHaveLength( 1 );
		expect( remaining[ 0 ].querySelector( 'input' ).value ).toBe( '' );
	} );

	it( 'fetches URL content via fetch, updates status and errors, and toggles hidden preview', async () => {
		const deferred = createDeferredFetch();
		document.body.innerHTML = `
			<div class="wrap"><h1>AI Settings</h1></div>
			<div class="pwai-url-section">
				<div class="pwai-url-list" data-name-prefix="pwai_settings[example_urls]">
					<div class="pwai-url-row">
						<div class="pwai-url-row__inputs">
							<input type="url" class="regular-text" name="pwai_settings[example_urls][]" value="https://example.org/page" />
							<button type="button" class="button pwai-url-remove">Remove</button>
							<div class="notice inline notice-info pwai-url-status pwai-url-status--pending"><p>Not fetched</p></div>
						</div>
						<div class="pwai-url-preview" hidden></div>
					</div>
					<div class="pwai-url-row">
						<div class="pwai-url-row__inputs">
							<input type="url" class="regular-text" name="pwai_settings[example_urls][]" value="https://example.org/blocked" />
							<button type="button" class="button pwai-url-remove">Remove</button>
							<div class="notice inline notice-info pwai-url-status pwai-url-status--pending"><p>Not fetched</p></div>
						</div>
						<div class="pwai-url-preview" hidden></div>
					</div>
				</div>
				<button type="button" class="button pwai-fetch-all-btn" data-language="">Fetch All URLs</button>
			</div>
		`;

		loadPluginScript( 'assets/js/pwai-admin.js' );

		const fetchBtn = document.querySelector( '.pwai-fetch-all-btn' );
		fetchBtn.click();

		expect( deferred.fetchMock ).toHaveBeenCalledWith(
			'/wp-json/pwai/v1/fetch-urls',
			expect.objectContaining( {
				method: 'POST',
				headers: expect.objectContaining( {
					'X-WP-Nonce': 'nonce-value',
					'Content-Type': 'application/json',
				} ),
				body: JSON.stringify( {
					urls: [
						'https://example.org/page',
						'https://example.org/blocked',
					],
					language: '',
				} ),
			} )
		);
		expect( fetchBtn.disabled ).toBe( true );

		deferred.resolveJson( {
			results: {
				'https://example.org/page': {
					text: 'Fetched page text',
					fetched_at: 1_699_999_880,
					error: '',
				},
				'https://example.org/blocked': {
					text: '',
					fetched_at: '',
					error: 'Blocked URL',
				},
			},
		} );
		await flushPromises();

		const rows = document.querySelectorAll( '.pwai-url-row' );
		const okStatus = rows[ 0 ].querySelector( '.pwai-url-status' );
		expect(
			okStatus.classList.contains( 'pwai-url-status--fetched' )
		).toBe( true );
		expect( okStatus.classList.contains( 'notice-success' ) ).toBe( true );
		expect( okStatus.textContent ).toMatch( /\b2\b/ );
		expect(
			window.pwaiAdmin.urlContent[ '' ][ 'https://example.org/page' ].text
		).toBe( 'Fetched page text' );

		const errStatus = rows[ 1 ].querySelector( '.pwai-url-status' );
		expect( errStatus.classList.contains( 'pwai-url-status--error' ) ).toBe(
			true
		);
		expect( errStatus.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( errStatus.textContent ).toBe( 'Blocked URL' );
		expect(
			window.pwaiAdmin.urlContent[ '' ][ 'https://example.org/blocked' ]
		).toBeUndefined();
		expect( fetchBtn.disabled ).toBe( false );

		const toggle = rows[ 0 ].querySelector( '.pwai-url-preview__toggle' );
		const preview = rows[ 0 ].querySelector( '.pwai-url-preview__text' );
		expect( preview.hidden ).toBe( true );

		toggle.click();
		expect( preview.hidden ).toBe( false );
		expect( preview.value ).toBe( 'Fetched page text' );

		toggle.click();
		expect( preview.hidden ).toBe( true );
	} );

	it( 'generates single and bulk context fields with bubbling events, undo, and error notices', async () => {
		const deferred = createDeferredFetch();
		document.body.innerHTML = `
			<div class="wrap"><h1>AI Settings</h1></div>
			<div class="pwai-context-section" data-lang="de">
				<div class="pwai-lang-field">
					<textarea data-field="audience">Original audience</textarea>
					<button type="button" class="button pwai-generate-btn" data-field="audience" data-language="de">Generate</button>
				</div>
				<div class="pwai-lang-field">
					<textarea data-field="identity">Original identity</textarea>
					<button type="button" class="button pwai-generate-btn" data-field="identity" data-language="de">Generate</button>
				</div>
				<div>
					<button type="button" class="button pwai-generate-all-btn" data-language="de">Generate All Context</button>
				</div>
			</div>
		`;

		loadPluginScript( 'assets/js/pwai-admin.js' );

		const section = document.querySelector( '.pwai-context-section' );
		const audience = section.querySelector(
			'textarea[data-field="audience"]'
		);
		const identity = section.querySelector(
			'textarea[data-field="identity"]'
		);
		const events = [];
		section.addEventListener( 'input', () => events.push( 'input' ) );
		section.addEventListener( 'change', () => events.push( 'change' ) );

		// Single-field generation + undo.
		section.querySelector( '.pwai-generate-btn' ).click();
		expect( deferred.fetchMock ).toHaveBeenCalledWith(
			'/wp-json/pwai/v1/generate',
			expect.objectContaining( {
				method: 'POST',
				body: JSON.stringify( { field: 'audience', language: 'de' } ),
			} )
		);
		deferred.resolveJson( { value: 'Generated German audience' } );
		await flushPromises();

		expect( audience.value ).toBe( 'Generated German audience' );
		expect( events ).toEqual( [ 'input', 'change' ] );

		section.querySelector( '.pwai-undo-link' ).click();
		expect( audience.value ).toBe( 'Original audience' );

		// Bulk generation + bulk undo.
		const bulkFetch = createDeferredFetch();
		section.querySelector( '.pwai-generate-all-btn' ).click();
		expect( bulkFetch.fetchMock ).toHaveBeenCalledWith(
			'/wp-json/pwai/v1/generate',
			expect.objectContaining( {
				body: JSON.stringify( { field: 'all', language: 'de' } ),
			} )
		);
		bulkFetch.resolveJson( {
			fields: { audience: 'Bulk audience', identity: 'Bulk identity' },
		} );
		await flushPromises();

		expect( audience.value ).toBe( 'Bulk audience' );
		expect( identity.value ).toBe( 'Bulk identity' );

		section.querySelector( '.pwai-bulk-undo .pwai-undo-link' ).click();
		expect( audience.value ).toBe( 'Original audience' );
		expect( identity.value ).toBe( 'Original identity' );

		// HTTP error renders notice and re-enables button.
		const errFetch = createDeferredFetch();
		const btn = section.querySelector( '.pwai-generate-btn' );
		btn.click();
		errFetch.resolveJson(
			{ message: 'Rate limited', data: { debug_summary: 'status: 429' } },
			{ ok: false, status: 429, statusText: 'Too Many Requests' }
		);
		await flushPromises();

		const notice = document.querySelector( '.notice-error' );
		expect( notice ).not.toBeNull();
		expect( notice.textContent ).toContain( 'Rate limited (status: 429)' );
		expect( btn.disabled ).toBe( false );
	} );
} );
