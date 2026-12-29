/**
 * PressWOW AI admin settings JavaScript (vanilla ES).
 *
 * @package
 */
( () => {
	'use strict';

	const config = window.pwaiAdmin || {};

	window.__pwaiAdminController?.abort();
	const controller = new AbortController();
	window.__pwaiAdminController = controller;
	const { signal } = controller;

	const el = ( tag, attrs = {}, ...children ) => {
		const node = document.createElement( tag );
		for ( const [ k, v ] of Object.entries( attrs ) ) {
			if ( v === undefined || v === null || v === false ) {
				continue;
			}
			if ( k === 'className' || k === 'textContent' ) {
				node[ k ] = v;
			} else if ( k in node && typeof v === 'boolean' ) {
				node[ k ] = v;
			} else {
				node.setAttribute( k, String( v ) );
			}
		}
		if ( children.length ) {
			node.append( ...children );
		}
		return node;
	};

	const setFieldValue = ( field, value ) => {
		field.value = value;
		field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
		field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
	};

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

	const showNotice = ( message, type ) => {
		const dismiss = el(
			'button',
			{ type: 'button', className: 'notice-dismiss' },
			el( 'span', {
				className: 'screen-reader-text',
				textContent: 'Dismiss this notice.',
			} )
		);
		const notice = el(
			'div',
			{ className: `notice notice-${ type } is-dismissible` },
			el( 'p', { textContent: message } ),
			dismiss
		);
		dismiss.addEventListener( 'click', () => notice.remove(), { signal } );
		document.querySelector( '.wrap h1' )?.after( notice );
		setTimeout( () => notice.remove(), 8000 );
	};

	const showProgress = ( container, isBulk ) => {
		const fill = el( 'div', { className: 'pwai-progress__fill' } );
		const status = el( 'div', {
			className: 'pwai-progress__status',
			textContent: config.i18n.progressAnalyzing,
		} );
		const bar = el( 'div', { className: 'pwai-progress__bar' }, fill );
		const progress = el(
			'div',
			{ className: 'pwai-progress' },
			bar,
			status
		);
		container.append( progress );
		void fill.offsetWidth;
		const secs = isBulk ? 90 : 40;
		fill.style.transition = `width ${ secs }s cubic-bezier(0.1, 0.05, 0.1, 1)`;
		fill.style.width = '90%';

		const steps = [
			[ isBulk ? 5000 : 4000, config.i18n.progressGenerating ],
			[ isBulk ? 30000 : 20000, config.i18n.progressAlmost ],
		];
		const timers = steps.map( ( [ ms, label ] ) =>
			setTimeout( () => {
				status.textContent = label;
			}, ms )
		);

		return {
			remove() {
				timers.forEach( clearTimeout );
				fill.style.transition = 'width 0.3s ease';
				fill.style.width = '100%';
				setTimeout( () => progress.remove(), 400 );
			},
		};
	};

	const makeUndoLink = ( onUndo ) => {
		const link = el( 'a', {
			href: '#',
			className: 'pwai-undo-link',
			textContent: config.i18n.undo,
		} );
		link.addEventListener(
			'click',
			( event ) => {
				event.preventDefault();
				onUndo();
			},
			{ signal }
		);
		return link;
	};

	const timeAgo = ( value ) => {
		const ts =
			typeof value === 'number'
				? value
				: Math.floor( new Date( value ).getTime() / 1000 );
		const sec = Math.floor( Date.now() / 1000 ) - ts;
		if ( sec < 60 ) {
			return '< 1 min ago';
		}
		if ( sec < 3600 ) {
			return `${ Math.floor( sec / 60 ) } min ago`;
		}
		if ( sec < 86400 ) {
			return `${ Math.floor( sec / 3600 ) } hr ago`;
		}
		return `${ Math.floor( sec / 86400 ) } d ago`;
	};

	const createUrlStatus = ( data ) => {
		const hasError = Boolean( data?.error );
		const fetched = ! hasError && Boolean( data?.fetched_at );
		let mod = 'notice-info pwai-url-status--pending';
		let text = config.i18n.notFetched;
		if ( hasError ) {
			mod = 'notice-error pwai-url-status--error';
			text = data.error;
		} else if ( fetched ) {
			mod = 'notice-success pwai-url-status--fetched';
			text = timeAgo( data.fetched_at );
		}
		return el(
			'div',
			{
				className: `notice inline pwai-url-status ${ mod }`,
				role: hasError ? 'alert' : 'status',
			},
			el( 'p', { textContent: text } )
		);
	};

	const createUrlPreview = ( data ) => {
		if ( ! data?.text ) {
			return el( 'div', { className: 'pwai-url-preview', hidden: true } );
		}
		const ta = el( 'textarea', {
			className: 'pwai-url-preview__text',
			rows: '6',
			readOnly: true,
			hidden: true,
		} );
		ta.value = data.text;
		const toggle = el( 'a', {
			href: '#',
			className: 'pwai-url-preview__toggle',
			textContent: config.i18n.showPreview,
		} );
		return el( 'div', { className: 'pwai-url-preview' }, toggle, ta );
	};

	const createEmptyUrlRow = ( list ) => {
		const input = el( 'input', {
			type: 'url',
			className: 'regular-text',
			name: `${ list.dataset.namePrefix || '' }[]`,
			placeholder: 'https://',
		} );
		const removeBtn = el( 'button', {
			type: 'button',
			className: 'button pwai-url-remove',
			textContent: config.i18n.removeUrl,
		} );
		const inputs = el(
			'div',
			{ className: 'pwai-url-row__inputs' },
			input,
			removeBtn,
			createUrlStatus( null )
		);
		return el(
			'div',
			{ className: 'pwai-url-row' },
			inputs,
			createUrlPreview( null )
		);
	};

	async function runAction( btn, label, endpoint, body, ms, isBulk, onOk ) {
		const originalText = btn.textContent;
		const progress = showProgress( btn.parentElement, isBulk );
		btn.disabled = true;
		btn.textContent = label;

		try {
			onOk( await postJson( endpoint, body, ms ) );
		} catch ( err ) {
			const msg =
				err instanceof Error && err.message
					? err.message
					: formatError( null );
			showNotice( msg, 'error' );
		} finally {
			progress.remove();
			btn.disabled = false;
			btn.textContent = originalText;
		}
	}

	const generateContext = ( btn, field, language, section ) => {
		const isBulk = field === 'all';
		const names = isBulk ? config.fields || [] : [ field ];
		const getField = ( name ) =>
			section.querySelector( `textarea[data-field="${ name }"]` );
		const prev = {};
		names.forEach( ( name ) => {
			const ta = getField( name );
			if ( ta ) {
				prev[ name ] = ta.value;
			}
		} );

		runAction(
			btn,
			config.i18n.generating,
			'generate',
			{ field, language },
			isBulk ? 180000 : 150000,
			isBulk,
			( res ) => {
				const values = isBulk ? res?.fields : { [ field ]: res?.value };
				if (
					! values ||
					( ! isBulk &&
						( res?.value === null || res?.value === undefined ) )
				) {
					if ( ! isBulk ) {
						showNotice(
							config.i18n.error + config.i18n.noContent,
							'warning'
						);
					}
					return;
				}
				const applyValues = ( map ) => {
					for ( const [ name, val ] of Object.entries( map ) ) {
						const ta = getField( name );
						if ( ta ) {
							setFieldValue( ta, val );
						}
					}
				};
				applyValues( values );

				const host = isBulk ? section : btn.parentElement;
				const sel = isBulk
					? '.pwai-bulk-undo'
					: ':scope > .pwai-undo-notice';
				host?.querySelectorAll( sel ).forEach( ( n ) => n.remove() );

				let notice;
				const undo = makeUndoLink( () => {
					applyValues( prev );
					notice.remove();
				} );
				if ( isBulk ) {
					notice = el(
						'div',
						{ className: 'notice notice-success pwai-bulk-undo' },
						el( 'p', {}, `${ config.i18n.generateAll } `, undo )
					);
					section.prepend( notice );
				} else {
					notice = el(
						'span',
						{ className: 'pwai-undo-notice' },
						undo
					);
					btn.after( notice );
				}
				setTimeout( () => notice.remove(), isBulk ? 10000 : 8000 );
			}
		);
	};

	const fetchAllUrls = ( language, section, btn ) => {
		const urls = Array.from(
			section.querySelectorAll( 'input[type="url"]' ),
			( input ) => String( input.value || '' ).trim()
		).filter( Boolean );
		if ( ! urls.length ) {
			return;
		}

		runAction(
			btn,
			config.i18n.fetching,
			'fetch-urls',
			{ urls, language },
			120000,
			false,
			( res ) => {
				if ( ! res?.results ) {
					return;
				}
				section
					.querySelectorAll( '.pwai-url-row' )
					.forEach( ( row ) => {
						const url = String(
							row.querySelector( 'input[type="url"]' )?.value ||
								''
						).trim();
						const result = url && res.results[ url ];
						if ( ! result ) {
							return;
						}
						row.querySelector( '.pwai-url-status' )?.remove();
						row.querySelector( '.pwai-url-row__inputs' )?.append(
							createUrlStatus( result )
						);
						row.querySelector( '.pwai-url-preview' )?.remove();
						row.append( createUrlPreview( result ) );
					} );

				config.urlContent = config.urlContent || {};
				config.urlContent[ language ] =
					config.urlContent[ language ] || {};
				for ( const [ url, data ] of Object.entries( res.results ) ) {
					if ( ! data.error ) {
						config.urlContent[ language ][ url ] = data;
					}
				}
			}
		);
	};

	const syncModelChoices = () => {
		const providerEl = document.getElementById( 'pwai-ai-provider' );
		const modelEl = document.getElementById( 'pwai-ai-model' );
		if ( ! providerEl || ! modelEl ) {
			return;
		}

		const provider = providerEl.value || '';
		const options = Array.from( modelEl.options );
		let selectedVisible = false;

		for ( const opt of options ) {
			const optProvider = opt.dataset.provider || '';
			opt.hidden =
				optProvider !== '' &&
				( provider === '' || optProvider !== provider );
			if ( ! opt.hidden && opt.value === modelEl.value ) {
				selectedVisible = true;
			}
		}

		if ( ! selectedVisible ) {
			const first = options.find( ( opt ) => ! opt.hidden );
			if ( first ) {
				modelEl.value = first.value;
			}
		}
	};

	const handleClick = ( event ) => {
		const target = event.target;
		if ( ! target?.closest ) {
			return;
		}

		const genBtn = target.closest( '.pwai-generate-btn' );
		if ( genBtn ) {
			const field = genBtn.dataset.field || '';
			const lang = genBtn.dataset.language || '';
			const wrap = genBtn.closest( '.pwai-lang-field' );
			if ( wrap?.querySelector( `textarea[data-field="${ field }"]` ) ) {
				generateContext( genBtn, field, lang, wrap );
			}
			return;
		}

		const genAllBtn = target.closest( '.pwai-generate-all-btn' );
		if ( genAllBtn ) {
			const lang = genAllBtn.dataset.language || '';
			const section = genAllBtn.closest( '.pwai-context-section' );
			if ( section ) {
				generateContext( genAllBtn, 'all', lang, section );
			}
			return;
		}

		const addBtn = target.closest( '.pwai-url-add' );
		if ( addBtn ) {
			const list = addBtn
				.closest( '.pwai-url-section' )
				?.querySelector( '.pwai-url-list' );
			list?.append( createEmptyUrlRow( list ) );
			return;
		}

		const removeBtn = target.closest( '.pwai-url-remove' );
		if ( removeBtn ) {
			const list = removeBtn.closest( '.pwai-url-list' );
			removeBtn.closest( '.pwai-url-row' )?.remove();
			if ( list && ! list.querySelector( '.pwai-url-row' ) ) {
				list.append( createEmptyUrlRow( list ) );
			}
			return;
		}

		const fetchBtn = target.closest( '.pwai-fetch-all-btn' );
		if ( fetchBtn ) {
			const section = fetchBtn.closest( '.pwai-url-section' );
			if ( section ) {
				const lang = fetchBtn.dataset.language || '';
				fetchAllUrls( lang, section, fetchBtn );
			}
			return;
		}

		const toggle = target.closest( '.pwai-url-preview__toggle' );
		if ( toggle ) {
			event.preventDefault();
			const content = toggle.parentElement?.querySelector(
				'.pwai-url-preview__text'
			);
			if ( ! content ) {
				return;
			}
			const show = content.hidden || content.style.display === 'none';
			content.hidden = ! show;
			if ( show ) {
				content.style.display = '';
			}
			toggle.textContent = show
				? config.i18n.hidePreview
				: config.i18n.showPreview;
		}
	};

	const boot = () => {
		if ( ! config.i18n ) {
			return;
		}
		document.addEventListener(
			'change',
			( event ) => {
				if ( event.target?.id === 'pwai-ai-provider' ) {
					syncModelChoices();
				}
			},
			{ signal }
		);
		document.addEventListener( 'click', handleClick, { signal } );
		syncModelChoices();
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
