/**
 * PressWOW AI — Field Button JavaScript (vanilla ES).
 *
 * @package
 */
( () => {
	'use strict';

	const config = window.pwaiFieldButton || {};

	window.__pwaiFieldButtonController?.abort();
	const controller = new AbortController();
	window.__pwaiFieldButtonController = controller;
	const { signal } = controller;

	const formatError = ( payload, fallback = '' ) => {
		const prefix = config.i18n?.error || '';
		if ( ! payload?.message ) {
			return `${ prefix }${ fallback }`;
		}
		const debug = payload.data?.debug_summary;
		return `${ prefix }${ payload.message }${
			debug ? ` (${ debug })` : ''
		}`;
	};

	async function postJson( endpoint, body, timeoutMs ) {
		const req = new AbortController();
		let timer;

		try {
			timer = setTimeout( () => req.abort(), timeoutMs );
			const res = await fetch( `${ config.restUrl }${ endpoint }`, {
				method: 'POST',
				headers: {
					'X-WP-Nonce': config.nonce,
					'Content-Type': 'application/json',
				},
				body: JSON.stringify( body ),
				signal: req.signal,
			} );
			const payload = await res.json().catch( () => null );
			if ( ! res.ok ) {
				const fallback = res.statusText || String( res.status );
				throw new Error( formatError( payload, fallback ) );
			}
			return payload;
		} catch ( err ) {
			if ( err instanceof Error && err.name === 'AbortError' ) {
				throw new Error( formatError( null, 'Request timed out' ) );
			}
			throw err;
		} finally {
			clearTimeout( timer );
		}
	}

	const clearErrors = ( btn ) => {
		btn.parentElement
			?.querySelectorAll( ':scope > .pwai-field-btn-error' )
			.forEach( ( node ) => node.remove() );
	};

	const showInlineError = ( btn, message ) => {
		clearErrors( btn );
		const errorEl = document.createElement( 'span' );
		errorEl.className = 'notice notice-error inline pwai-field-btn-error';
		errorEl.setAttribute( 'role', 'alert' );
		const textEl = document.createElement( 'span' );
		textEl.textContent = message;
		errorEl.append( textEl );
		btn.after( errorEl );
		setTimeout( () => errorEl.remove(), 5000 );
	};

	const setSpinning = ( icon, spinning ) => {
		if ( ! icon ) {
			return;
		}
		icon.classList.toggle( 'dashicons-star-filled', ! spinning );
		icon.classList.toggle( 'dashicons-update', spinning );
		icon.classList.toggle( 'pwai-field-btn--spinning', spinning );
	};

	async function handleClick( event, btn ) {
		event.preventDefault();
		if ( btn.disabled ) {
			return;
		}

		const postId = parseInt( btn.dataset.pwaiPostId || '', 10 );
		const prompt = btn.dataset.pwaiPrompt || '';
		const template = btn.dataset.pwaiTemplate || '';
		const templatePath = btn.dataset.pwaiTemplatePath || '';
		const target = btn.dataset.pwaiTarget || '';
		const image = parseInt( btn.dataset.pwaiImage || '0', 10 ) || 0;

		if (
			! postId ||
			( ! prompt && ! template && ! templatePath ) ||
			! target
		) {
			return;
		}

		const icon = btn.querySelector( '.dashicons' );
		btn.disabled = true;
		clearErrors( btn );
		setSpinning( icon, true );

		try {
			const res = await postJson(
				'field-generate',
				{
					post_id: postId,
					prompt,
					template,
					template_path: templatePath,
					image,
				},
				150000
			);
			if ( res?.value !== null && res?.value !== undefined ) {
				document.querySelectorAll( target ).forEach( ( field ) => {
					field.value = res.value;
					for ( const type of [ 'input', 'change', 'blur' ] ) {
						field.dispatchEvent(
							new Event( type, { bubbles: true } )
						);
					}
				} );
			}
		} catch ( err ) {
			const msg =
				err instanceof Error && err.message
					? err.message
					: formatError( null );
			showInlineError( btn, msg );
		} finally {
			btn.disabled = false;
			setSpinning( icon, false );
		}
	}

	const initQuickEdit = () => {
		const tpl = document.getElementById(
			'pwai-quick-edit-button-template'
		);
		if (
			! tpl ||
			typeof window.inlineEditPost?.edit !== 'function' ||
			window.inlineEditPost.pwaiWrapped
		) {
			return;
		}

		const origEdit = window.inlineEditPost.edit;
		window.inlineEditPost.edit = function ( id, ...rest ) {
			origEdit.apply( this, [ id, ...rest ] );

			const postId = typeof id === 'object' ? this.getId( id ) : id;
			const row = postId && document.getElementById( `edit-${ postId }` );
			if ( ! row ) {
				return;
			}

			const title = row.querySelector( 'input[name="post_title"]' );
			if ( title && ! row.querySelector( '.pwai-field-btn' ) ) {
				title.after(
					...Array.from( tpl.childNodes, ( n ) =>
						n.cloneNode( true )
					)
				);
			}

			row.querySelectorAll( '.pwai-field-btn' ).forEach( ( btn ) => {
				btn.setAttribute( 'data-pwai-post-id', String( postId ) );
			} );
		};
		window.inlineEditPost.pwaiWrapped = true;
	};

	const boot = () => {
		initQuickEdit();
		if ( ! config.restUrl || ! config.nonce ) {
			return;
		}
		document.addEventListener(
			'click',
			( event ) => {
				const btn = event.target?.closest?.( '.pwai-field-btn' );
				if ( btn ) {
					handleClick( event, btn );
				}
			},
			{ signal }
		);
	};

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', boot, {
			once: true,
			signal,
		} );
	} else {
		boot();
	}
} )();
