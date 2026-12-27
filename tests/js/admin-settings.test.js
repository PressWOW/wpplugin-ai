const {
	createAjaxRequest,
	flushPromises,
	loadPluginScript,
	setupJQuery,
} = require( './script-loader' );

function setAdminConfig() {
	window.pwaiAdmin = {
		restUrl: '/wp-json/pwai/v1/',
		nonce: 'nonce-value',
		urlContent: {
			'': {},
		},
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

describe( 'PressWOW AI admin settings script', () => {
	let $;

	beforeEach( () => {
		jest.useFakeTimers();
		jest.spyOn( Date, 'now' ).mockReturnValue( 1_700_000_000_000 );
		$ = setupJQuery();
		setAdminConfig();
	} );

	afterEach( () => {
		$( document ).off();
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete window.pwaiAdmin;
		delete global.jQuery;
		delete global.$;
		delete window.jQuery;
		delete window.$;
		document.body.innerHTML = '';
	} );

	it( 'filters model options to the selected provider and resets hidden selections', async () => {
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
		$( '#pwai-ai-model' ).val( 'gemini-pro' );

		loadPluginScript( 'assets/js/pwai-admin.js' );
		await flushPromises();

		$( '#pwai-ai-provider' ).val( 'openai' ).trigger( 'change' );

		expect(
			$( '#pwai-ai-model option[value="gpt-4.1"]' ).prop( 'hidden' )
		).toBe( false );
		expect(
			$( '#pwai-ai-model option[value="gemini-pro"]' ).prop( 'hidden' )
		).toBe( true );
		expect( $( '#pwai-ai-model' ).val() ).toBe( '' );
	} );

	it( 'adds URL rows and keeps one empty row after removing the last URL', async () => {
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
		await flushPromises();

		$( '.pwai-url-add' ).trigger( 'click' );

		expect( $( '.pwai-url-row' ) ).toHaveLength( 2 );
		expect(
			$( '.pwai-url-row' ).last().find( 'input' ).attr( 'name' )
		).toBe( 'pwai_settings[example_urls][]' );
		expect(
			$( '.pwai-url-row' ).last().find( '.pwai-url-status' ).text()
		).toBe( 'Not fetched' );
		const pendingClasses = $( '.pwai-url-row' )
			.last()
			.find( '.pwai-url-status' )
			.attr( 'class' );
		expect( pendingClasses ).toContain( 'notice' );
		expect( pendingClasses ).toContain( 'notice-info' );
		expect( pendingClasses ).toContain( 'inline' );

		$( '.pwai-url-remove' ).first().trigger( 'click' );
		$( '.pwai-url-remove' ).first().trigger( 'click' );

		expect( $( '.pwai-url-row' ) ).toHaveLength( 1 );
		expect( $( '.pwai-url-row input' ).val() ).toBe( '' );
		expect( $( '.pwai-url-row .pwai-url-status' ).text() ).toBe(
			'Not fetched'
		);
	} );

	it( 'fetches URL content, refreshes row status, and exposes a preview toggle', async () => {
		const ajax = createAjaxRequest();
		jest.spyOn( $, 'ajax' ).mockReturnValue( ajax.chain );
		document.body.innerHTML = `
			<div class="wrap"><h1>AI Settings</h1></div>
			<div class="pwai-url-section">
				<div class="pwai-url-list" data-name-prefix="pwai_settings[example_urls]">
					<div class="pwai-url-row">
						<div class="pwai-url-row__inputs">
							<input type="url" class="regular-text" name="pwai_settings[example_urls][]" value="https://example.org/page" />
							<button type="button" class="button pwai-url-remove">Remove</button>
							<span class="pwai-url-status pwai-url-status--pending">Not fetched</span>
						</div>
						<div class="pwai-url-preview" style="display:none;"></div>
					</div>
				</div>
				<button type="button" class="button pwai-fetch-all-btn" data-language="">Fetch All URLs</button>
			</div>
		`;

		loadPluginScript( 'assets/js/pwai-admin.js' );
		await flushPromises();

		$( '.pwai-fetch-all-btn' ).trigger( 'click' );

		expect( $.ajax ).toHaveBeenCalledWith(
			expect.objectContaining( {
				url: '/wp-json/pwai/v1/fetch-urls',
				method: 'POST',
				data: JSON.stringify( {
					urls: [ 'https://example.org/page' ],
					language: '',
				} ),
			} )
		);
		expect( $( '.pwai-fetch-all-btn' ).prop( 'disabled' ) ).toBe( true );

		ajax.resolve( {
			results: {
				'https://example.org/page': {
					text: 'Fetched page text',
					fetched_at: 1_699_999_880,
					error: '',
				},
			},
		} );

		expect(
			$( '.pwai-url-status' ).hasClass( 'pwai-url-status--fetched' )
		).toBe( true );
		const fetchedClasses = $( '.pwai-url-status' ).attr( 'class' );
		expect( fetchedClasses ).toContain( 'notice' );
		expect( fetchedClasses ).toContain( 'notice-success' );
		expect( fetchedClasses ).toContain( 'inline' );
		expect( $( '.pwai-url-status' ).text() ).toBe( '2 min ago' );
		expect(
			window.pwaiAdmin.urlContent[ '' ][ 'https://example.org/page' ].text
		).toBe( 'Fetched page text' );
		expect( $( '.pwai-fetch-all-btn' ).prop( 'disabled' ) ).toBe( false );

		$( '.pwai-url-preview__toggle' ).trigger( 'click' );

		expect( $( '.pwai-url-preview__toggle' ).text() ).toBe( 'Hide' );
		expect( $( '.pwai-url-preview__text' ).css( 'display' ) ).not.toBe(
			'none'
		);
		expect( $( '.pwai-url-preview__text' ).val() ).toBe(
			'Fetched page text'
		);
	} );
} );
