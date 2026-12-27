const {
	createAjaxRequest,
	flushPromises,
	loadPluginScript,
	setupJQuery,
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

describe( 'PressWOW AI field button', () => {
	let $;

	beforeEach( () => {
		jest.useFakeTimers();
		$ = setupJQuery();
		document.body.innerHTML = `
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
		$( document ).off();
		jest.useRealTimers();
		jest.restoreAllMocks();
		delete window.pwaiFieldButton;
		delete global.jQuery;
		delete global.$;
		delete window.jQuery;
		delete window.$;
		document.body.innerHTML = '';
	} );

	it( 'posts field generation payload and writes the generated value to the target field', async () => {
		const ajax = createAjaxRequest();
		const changeHandler = jest.fn();
		const blurHandler = jest.fn();

		jest.spyOn( $, 'ajax' ).mockReturnValue( ajax.chain );
		loadPluginScript( 'assets/js/pwai-field-button.js' );
		await flushPromises();

		$( '#target' ).on( 'change', changeHandler );
		$( '#target' ).on( 'blur', blurHandler );
		$( '.pwai-field-btn' ).trigger( 'click' );

		expect( $.ajax ).toHaveBeenCalledWith(
			expect.objectContaining( {
				url: '/wp-json/pwai/v1/field-generate',
				method: 'POST',
				headers: expect.objectContaining( {
					'X-WP-Nonce': 'nonce-value',
					'Content-Type': 'application/json',
				} ),
				data: JSON.stringify( {
					post_id: 42,
					prompt: 'Write an excerpt',
					template: '',
					template_path: '',
					image: 0,
				} ),
			} )
		);
		expect( $( '.pwai-field-btn' ).prop( 'disabled' ) ).toBe( true );
		expect( $( '.dashicons' ).hasClass( 'dashicons-star-filled' ) ).toBe(
			false
		);
		expect( $( '.dashicons' ).hasClass( 'dashicons-update' ) ).toBe( true );
		expect( $( '.dashicons' ).hasClass( 'pwai-field-btn--spinning' ) ).toBe(
			true
		);

		ajax.resolve( { value: 'Generated excerpt' } );

		expect( $( '#target' ).val() ).toBe( 'Generated excerpt' );
		expect( changeHandler ).toHaveBeenCalledTimes( 1 );
		expect( blurHandler ).toHaveBeenCalledTimes( 1 );
		expect( $( '.pwai-field-btn' ).prop( 'disabled' ) ).toBe( false );
		expect( $( '.dashicons' ).hasClass( 'dashicons-star-filled' ) ).toBe(
			true
		);
		expect( $( '.dashicons' ).hasClass( 'dashicons-update' ) ).toBe(
			false
		);
		expect( $( '.dashicons' ).hasClass( 'pwai-field-btn--spinning' ) ).toBe(
			false
		);
		expect( $( '.dashicons' ).hasClass( 'dashicons-admin-generic' ) ).toBe(
			false
		);
	} );

	it( 'shows provider debug details on failed generation requests', async () => {
		const ajax = createAjaxRequest();

		jest.spyOn( $, 'ajax' ).mockReturnValue( ajax.chain );
		loadPluginScript( 'assets/js/pwai-field-button.js' );
		await flushPromises();

		$( '.pwai-field-btn' ).trigger( 'click' );
		ajax.reject( {
			responseJSON: {
				message: 'Provider unavailable',
				data: {
					debug_summary: 'stage: provider_request, status: 503',
				},
			},
			statusText: 'Service Unavailable',
		} );

		expect( $( '.pwai-field-btn-error' ).text() ).toBe(
			'Generation failed: Provider unavailable (stage: provider_request, status: 503)'
		);
		const errorClasses = $( '.pwai-field-btn-error' ).attr( 'class' );
		expect( errorClasses ).toContain( 'notice' );
		expect( errorClasses ).toContain( 'notice-error' );
		expect( errorClasses ).toContain( 'inline' );
		expect( $( '.pwai-field-btn-error' ).attr( 'role' ) ).toBe( 'alert' );
		expect( $( '.pwai-field-btn' ).prop( 'disabled' ) ).toBe( false );
		expect( $( '.dashicons' ).hasClass( 'dashicons-star-filled' ) ).toBe(
			true
		);
		expect( $( '.dashicons' ).hasClass( 'dashicons-update' ) ).toBe(
			false
		);

		jest.advanceTimersByTime( 5000 );
		expect( $( '.pwai-field-btn-error' ) ).toHaveLength( 0 );
	} );

	it( 'renders a Gutenberg error notice when editor generation fails', async () => {
		const apiFetch = require( '@wordpress/api-fetch' ).default;
		const { act, createElement } = require( 'react' );
		const { createRoot } = require( 'react-dom/client' );
		const onGenerated = jest.fn();
		const container = document.createElement( 'div' );
		global.IS_REACT_ACT_ENVIRONMENT = true;
		document.body.appendChild( container );
		apiFetch.mockRejectedValueOnce( new Error( 'Provider unavailable' ) );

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
				template_path: undefined,
			},
		} );
		expect( notice.textContent ).toBe( 'Provider unavailable' );
		expect( notice.dataset.status ).toBe( 'error' );
		expect( notice.dataset.dismissible ).toBe( 'false' );
		expect( onGenerated ).not.toHaveBeenCalled();

		act( () => root.unmount() );
	} );

	it( 'does not bind generation controls when REST configuration is missing', async () => {
		window.pwaiFieldButton = {
			i18n: {
				error: 'Generation failed: ',
			},
		};
		const ajaxSpy = jest.spyOn( $, 'ajax' );

		loadPluginScript( 'assets/js/pwai-field-button.js' );
		await flushPromises();

		$( '.pwai-field-btn' ).trigger( 'click' );

		expect( ajaxSpy ).not.toHaveBeenCalled();
		expect( $( '.pwai-field-btn' ).prop( 'disabled' ) ).toBe( false );
	} );
} );
