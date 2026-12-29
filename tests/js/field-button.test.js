const {
	cleanupScriptControllers,
	createDeferredFetch,
	flushPromises,
	loadPluginScript,
} = require( './script-loader' );

jest.mock(
	'@wordpress/api-fetch',
	() => ( {
		__esModule: true,
		default: jest.fn(),
	} ),
	{ virtual: true }
);

jest.mock(
	'@wordpress/components',
	() => {
		const React = require( 'react' );

		return {
			Button: ( { children, label, showTooltip, ...props } ) =>
				React.createElement(
					'button',
					{ ...props, type: 'button', 'aria-label': label },
					children
				),
			Notice: ( { children, className, isDismissible, status } ) =>
				React.createElement(
					'div',
					{
						className,
						'data-dismissible': String( isDismissible ),
						'data-status': status,
					},
					children
				),
		};
	},
	{ virtual: true }
);

jest.mock(
	'@wordpress/i18n',
	() => ( {
		__: ( message ) => message,
	} ),
	{ virtual: true }
);

jest.mock( '@wordpress/element', () => {
	const React = require( 'react' );

	return {
		useState: React.useState,
	};
} );

describe( 'PressWOW AI field button (vanilla ES + Gutenberg)', () => {
	beforeEach( () => {
		jest.useFakeTimers();
		document.body.innerHTML = `
			<div id="field-wrapper">
				<textarea id="target"></textarea>
				<button
					type="button"
					class="pwai-field-btn"
					data-pwai-post-id="42"
					data-pwai-prompt="Write an excerpt"
					data-pwai-template=""
					data-pwai-template-path=""
					data-pwai-target="#target"
					data-pwai-image="0"
				>
					<span class="dashicons dashicons-star-filled" aria-hidden="true"></span>
				</button>
			</div>
		`;
		window.pwaiFieldButton = {
			restUrl: '/wp-json/pwai/v1/',
			nonce: 'nonce-value',
			i18n: {
				error: 'Generation failed: ',
			},
		};
	} );

	afterEach( () => {
		cleanupScriptControllers();
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete window.pwaiFieldButton;
		delete window.inlineEditPost;
		delete global.fetch;
		document.body.innerHTML = '';
	} );

	it( 'posts field generation via fetch and dispatches native bubbling input, change, and blur events', async () => {
		const deferred = createDeferredFetch();
		loadPluginScript( 'assets/js/pwai-field-button.js' );

		const wrapper = document.getElementById( 'field-wrapper' );
		const target = document.getElementById( 'target' );
		const button = document.querySelector( '.pwai-field-btn' );
		const icon = document.querySelector( '.dashicons' );

		const targetEvents = [];
		const bubbledEvents = [];
		for ( const type of [ 'input', 'change', 'blur' ] ) {
			target.addEventListener( type, ( event ) =>
				targetEvents.push( { type, bubbles: event.bubbles } )
			);
			wrapper.addEventListener( type, () => bubbledEvents.push( type ) );
		}

		button.click();

		expect( deferred.fetchMock ).toHaveBeenCalledWith(
			'/wp-json/pwai/v1/field-generate',
			expect.objectContaining( {
				method: 'POST',
				headers: expect.objectContaining( {
					'X-WP-Nonce': 'nonce-value',
					'Content-Type': 'application/json',
				} ),
				body: JSON.stringify( {
					post_id: 42,
					prompt: 'Write an excerpt',
					template: '',
					template_path: '',
					image: 0,
				} ),
			} )
		);
		expect( button.disabled ).toBe( true );
		expect( icon.classList.contains( 'dashicons-star-filled' ) ).toBe(
			false
		);
		expect( icon.classList.contains( 'dashicons-update' ) ).toBe( true );
		expect( icon.classList.contains( 'pwai-field-btn--spinning' ) ).toBe(
			true
		);

		deferred.resolveJson( { value: 'Generated excerpt' } );
		await flushPromises();

		expect( target.value ).toBe( 'Generated excerpt' );
		expect( targetEvents ).toEqual( [
			{ type: 'input', bubbles: true },
			{ type: 'change', bubbles: true },
			{ type: 'blur', bubbles: true },
		] );
		expect( bubbledEvents ).toEqual( [ 'input', 'change', 'blur' ] );
		expect( button.disabled ).toBe( false );
		expect( icon.classList.contains( 'dashicons-star-filled' ) ).toBe(
			true
		);
		expect( icon.classList.contains( 'dashicons-update' ) ).toBe( false );
		expect( icon.classList.contains( 'pwai-field-btn--spinning' ) ).toBe(
			false
		);
	} );

	it( 'shows provider debug details on failed generation requests and clears after 5s', async () => {
		const deferred = createDeferredFetch();
		loadPluginScript( 'assets/js/pwai-field-button.js' );

		const button = document.querySelector( '.pwai-field-btn' );
		const icon = document.querySelector( '.dashicons' );

		button.click();
		deferred.resolveJson(
			{
				message: 'Provider unavailable',
				data: {
					debug_summary: 'stage: provider_request, status: 503',
				},
			},
			{ ok: false, status: 503, statusText: 'Service Unavailable' }
		);
		await flushPromises();

		const errorEl = document.querySelector( '.pwai-field-btn-error' );
		expect( errorEl ).not.toBeNull();
		expect( errorEl.textContent ).toBe(
			'Generation failed: Provider unavailable (stage: provider_request, status: 503)'
		);
		expect( errorEl.classList.contains( 'notice' ) ).toBe( true );
		expect( errorEl.classList.contains( 'notice-error' ) ).toBe( true );
		expect( errorEl.classList.contains( 'inline' ) ).toBe( true );
		expect( errorEl.getAttribute( 'role' ) ).toBe( 'alert' );
		expect( button.disabled ).toBe( false );
		expect( icon.classList.contains( 'dashicons-star-filled' ) ).toBe(
			true
		);

		jest.advanceTimersByTime( 5000 );
		expect( document.querySelector( '.pwai-field-btn-error' ) ).toBeNull();
	} );

	it( 'clones the Quick Edit button template once and resolves object or numeric post IDs on inlineEditPost.edit', () => {
		document.body.innerHTML = `
			<div id="pwai-quick-edit-button-template" hidden>
				<button type="button" class="pwai-field-btn" data-pwai-post-id="0"></button>
			</div>
			<table><tbody>
				<tr id="edit-77"><td><input name="post_title" value="Hello" /></td></tr>
			</tbody></table>
		`;
		const origEdit = jest.fn();
		const getId = jest.fn( () => 77 );
		window.inlineEditPost = { edit: origEdit, getId };

		loadPluginScript( 'assets/js/pwai-field-button.js' );

		const triggerEl = document.createElement( 'button' );
		window.inlineEditPost.edit( triggerEl );
		window.inlineEditPost.edit( 77 );

		expect( origEdit ).toHaveBeenCalledTimes( 2 );
		expect( getId ).toHaveBeenCalledWith( triggerEl );
		const buttons = document.querySelectorAll( '#edit-77 .pwai-field-btn' );
		expect( buttons ).toHaveLength( 1 );
		expect( buttons[ 0 ].getAttribute( 'data-pwai-post-id' ) ).toBe( '77' );
	} );

	it( 'does not bind generation controls when REST configuration is missing', () => {
		window.pwaiFieldButton = { i18n: { error: 'Generation failed: ' } };
		const deferred = createDeferredFetch();

		loadPluginScript( 'assets/js/pwai-field-button.js' );

		const button = document.querySelector( '.pwai-field-btn' );
		button.click();

		expect( deferred.fetchMock ).not.toHaveBeenCalled();
		expect( button.disabled ).toBe( false );
	} );

	it( 'renders a Gutenberg error notice on failure and calls onGenerated on success', async () => {
		const apiFetch = require( '@wordpress/api-fetch' ).default;
		const { act, createElement } = require( 'react' );
		const { createRoot } = require( 'react-dom/client' );
		const onGenerated = jest.fn();
		const container = document.createElement( 'div' );
		global.IS_REACT_ACT_ENVIRONMENT = true;
		document.body.appendChild( container );

		require( '../../src/js/gutenberg/index.js' );
		const root = createRoot( container );

		await act( async () => {
			root.render(
				createElement( window.pwai.FieldButton, {
					onGenerated,
					postId: 42,
					prompt: 'Write an excerpt',
				} )
			);
		} );

		apiFetch.mockRejectedValueOnce( new Error( 'Provider unavailable' ) );
		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );

		const notice = container.querySelector( '.pwai-gutenberg-btn__error' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/pwai/v1/field-generate',
			method: 'POST',
			data: {
				post_id: 42,
				prompt: 'Write an excerpt',
				template_path: '',
			},
		} );
		expect( notice.textContent ).toBe( 'Provider unavailable' );
		expect( notice.dataset.status ).toBe( 'error' );
		expect( notice.dataset.dismissible ).toBe( 'false' );
		expect( onGenerated ).not.toHaveBeenCalled();

		apiFetch.mockResolvedValueOnce( { value: 'Generated Gutenberg text' } );
		await act( async () => {
			container.querySelector( 'button' ).click();
			await Promise.resolve();
		} );
		expect( onGenerated ).toHaveBeenCalledWith(
			'Generated Gutenberg text'
		);

		act( () => root.unmount() );
	} );
} );
