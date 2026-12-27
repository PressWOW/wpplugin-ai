/**
 * PressWOW AI admin JavaScript.
 *
 * Enhances the native settings page with model selection, AI generation,
 * URL row controls, and URL content fetching.
 *
 * @param {Object} $ jQuery.
 * @package
 */
( function ( $ ) {
	'use strict';

	const config = window.pwaiAdmin || {};

	function getAjaxErrorMessage( xhr ) {
		if ( xhr.responseJSON && xhr.responseJSON.message ) {
			let message = config.i18n.error + xhr.responseJSON.message;
			const debugSummary =
				xhr.responseJSON.data && xhr.responseJSON.data.debug_summary;

			if ( debugSummary ) {
				message += ' (' + debugSummary + ')';
			}

			return message;
		}

		return config.i18n.error + xhr.statusText;
	}

	function showNotice( message, type ) {
		const $notice = $( '<div>' )
			.addClass( 'notice notice-' + type + ' is-dismissible' )
			.append( $( '<p>' ).text( message ) )
			.append(
				$( '<button type="button" class="notice-dismiss">' ).append(
					'<span class="screen-reader-text">Dismiss this notice.</span>'
				)
			);

		$notice.find( '.notice-dismiss' ).on( 'click', function () {
			$notice.fadeOut( 200, function () {
				$notice.remove();
			} );
		} );

		$( '.wrap h1:first' ).after( $notice );

		setTimeout( function () {
			$notice.fadeOut( 400, function () {
				$notice.remove();
			} );
		}, 8000 );
	}

	function showProgress( $container, isBulk ) {
		const timers = [];
		const steps = isBulk
			? [
					{ label: config.i18n.progressAnalyzing, delay: 0 },
					{ label: config.i18n.progressGenerating, delay: 5000 },
					{ label: config.i18n.progressAlmost, delay: 30000 },
				]
			: [
					{ label: config.i18n.progressAnalyzing, delay: 0 },
					{ label: config.i18n.progressGenerating, delay: 4000 },
					{ label: config.i18n.progressAlmost, delay: 20000 },
				];

		const $progress = $( '<div class="pwai-progress">' );
		const $bar = $( '<div class="pwai-progress__bar">' );
		const $fill = $( '<div class="pwai-progress__fill">' );
		const $status = $( '<div class="pwai-progress__status">' ).text(
			steps[ 0 ].label
		);

		$bar.append( $fill );
		$progress.append( $bar ).append( $status );
		$container.append( $progress );

		$fill[ 0 ].offsetWidth; // eslint-disable-line no-unused-expressions
		$fill.css( {
			transition:
				'width ' +
				( isBulk ? 90 : 40 ) +
				's cubic-bezier(0.1, 0.05, 0.1, 1)',
			width: '90%',
		} );

		for ( let i = 1; i < steps.length; i++ ) {
			( function ( idx ) {
				const timer = setTimeout( function () {
					$status.text( steps[ idx ].label );
				}, steps[ idx ].delay );
				timers.push( timer );
			} )( i );
		}

		return {
			remove() {
				for ( let t = 0; t < timers.length; t++ ) {
					clearTimeout( timers[ t ] );
				}

				$fill.css( {
					transition: 'width 0.3s ease',
					width: '100%',
				} );

				setTimeout( function () {
					$progress.fadeOut( 300, function () {
						$progress.remove();
					} );
				}, 400 );
			},
		};
	}

	function showUndoNotice( $textarea, previousValue, $btn ) {
		$btn.siblings( '.pwai-undo-notice' ).remove();

		const $notice = $( '<span class="pwai-undo-notice">' ).append(
			$( '<a href="#" class="pwai-undo-link">' ).text( config.i18n.undo )
		);

		$notice.find( '.pwai-undo-link' ).on( 'click', function ( e ) {
			e.preventDefault();
			$textarea.val( previousValue ).trigger( 'change' );
			$notice.remove();
		} );

		$btn.after( $notice );

		setTimeout( function () {
			$notice.fadeOut( 400, function () {
				$notice.remove();
			} );
		}, 8000 );
	}

	function timeAgo( value ) {
		const ts =
			typeof value === 'number'
				? value
				: Math.floor( new Date( value ).getTime() / 1000 );
		const seconds = Math.floor( Date.now() / 1000 ) - ts;

		if ( seconds < 60 ) {
			return '< 1 min ago';
		}
		if ( seconds < 3600 ) {
			return Math.floor( seconds / 60 ) + ' min ago';
		}
		if ( seconds < 86400 ) {
			return Math.floor( seconds / 3600 ) + ' hr ago';
		}

		return Math.floor( seconds / 86400 ) + ' d ago';
	}

	function createUrlStatus( contentData ) {
		const $status = $(
			'<div class="notice inline pwai-url-status" role="status">'
		);
		const $message = $( '<p>' );

		if ( contentData && contentData.fetched_at ) {
			$status.addClass( 'notice-success pwai-url-status--fetched' );
			$message.text( timeAgo( contentData.fetched_at ) );
		} else {
			$status.addClass( 'notice-info pwai-url-status--pending' );
			$message.text( config.i18n.notFetched );
		}

		return $status.append( $message );
	}

	function createUrlPreview( contentData ) {
		const $wrap = $( '<div class="pwai-url-preview">' );

		if ( ! contentData || ! contentData.text ) {
			return $wrap.hide();
		}

		const $toggle = $(
			'<a href="#" class="pwai-url-preview__toggle">'
		).text( config.i18n.showPreview );
		const $content = $(
			'<textarea class="pwai-url-preview__text" rows="6" readonly>'
		)
			.val( contentData.text )
			.hide();

		$wrap.append( $toggle ).append( $content );

		return $wrap;
	}

	function createUrlRow( $list, value, contentData ) {
		const namePrefix = $list.data( 'namePrefix' );
		const $row = $( '<div class="pwai-url-row">' );
		const $inputRow = $( '<div class="pwai-url-row__inputs">' );
		const $input = $( '<input type="url" class="regular-text">' )
			.attr( 'name', namePrefix + '[]' )
			.attr( 'placeholder', 'https://' )
			.val( value || '' );
		const $removeBtn = $(
			'<button type="button" class="button pwai-url-remove">'
		).text( config.i18n.removeUrl );

		$inputRow
			.append( $input )
			.append( $removeBtn )
			.append( createUrlStatus( contentData ) );
		$row.append( $inputRow ).append( createUrlPreview( contentData ) );

		return $row;
	}

	function generateField( fieldName, $textarea, language, $btn ) {
		const previousValue = $textarea.val();
		const originalText = $btn.text();
		const progress = showProgress( $btn.parent(), false );

		$btn.prop( 'disabled', true ).text( config.i18n.generating );

		$.ajax( {
			url: config.restUrl + 'generate',
			method: 'POST',
			timeout: 150000,
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json',
			},
			data: JSON.stringify( {
				field: fieldName,
				language,
			} ),
			dataType: 'json',
		} )
			.done( function ( response ) {
				if (
					response &&
					response.value !== null &&
					response.value !== undefined
				) {
					$textarea.val( response.value ).trigger( 'change' );
					showUndoNotice( $textarea, previousValue, $btn );
				} else {
					showNotice(
						config.i18n.error + config.i18n.noContent,
						'warning'
					);
				}
			} )
			.fail( function ( xhr ) {
				showNotice( getAjaxErrorMessage( xhr ), 'error' );
			} )
			.always( function () {
				progress.remove();
				$btn.prop( 'disabled', false ).text( originalText );
			} );
	}

	function generateAll( language, $section, $btn ) {
		const previousValues = {};
		const originalText = $btn.text();

		$.each( config.fields, function ( _i, fieldName ) {
			const $textarea = $section.find(
				'textarea[data-field="' + fieldName + '"]'
			);

			if ( $textarea.length ) {
				previousValues[ fieldName ] = $textarea.val();
			}
		} );

		const progress = showProgress( $btn.parent(), true );

		$btn.prop( 'disabled', true ).text( config.i18n.generating );

		$.ajax( {
			url: config.restUrl + 'generate',
			method: 'POST',
			timeout: 180000,
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json',
			},
			data: JSON.stringify( {
				field: 'all',
				language,
			} ),
			dataType: 'json',
		} )
			.done( function ( response ) {
				if ( ! response || ! response.fields ) {
					return;
				}

				$.each( response.fields, function ( fieldName, value ) {
					const $textarea = $section.find(
						'textarea[data-field="' + fieldName + '"]'
					);

					if ( $textarea.length ) {
						$textarea.val( value ).trigger( 'change' );
					}
				} );

				$section.find( '.pwai-bulk-undo' ).remove();

				const $notice = $(
					'<div class="notice notice-success pwai-bulk-undo">'
				).append(
					$( '<p>' )
						.text( config.i18n.generateAll + ' ' )
						.append(
							$( '<a href="#" class="pwai-undo-link">' ).text(
								config.i18n.undo
							)
						)
				);

				$notice.find( '.pwai-undo-link' ).on( 'click', function ( e ) {
					e.preventDefault();

					$.each( previousValues, function ( fieldName, value ) {
						const $textarea = $section.find(
							'textarea[data-field="' + fieldName + '"]'
						);

						if ( $textarea.length ) {
							$textarea.val( value ).trigger( 'change' );
						}
					} );

					$notice.remove();
				} );

				$section.prepend( $notice );

				setTimeout( function () {
					$notice.fadeOut( 400, function () {
						$notice.remove();
					} );
				}, 10000 );
			} )
			.fail( function ( xhr ) {
				showNotice( getAjaxErrorMessage( xhr ), 'error' );
			} )
			.always( function () {
				progress.remove();
				$btn.prop( 'disabled', false ).text( originalText );
			} );
	}

	function fetchAllUrls( language, $section, $btn ) {
		const urls = [];

		$section.find( 'input[type="url"]' ).each( function () {
			const val = String( $( this ).val() || '' ).trim();

			if ( val ) {
				urls.push( val );
			}
		} );

		if ( ! urls.length ) {
			return;
		}

		const originalText = $btn.text();
		const progress = showProgress( $btn.parent(), false );

		$btn.prop( 'disabled', true ).text( config.i18n.fetching );

		$.ajax( {
			url: config.restUrl + 'fetch-urls',
			method: 'POST',
			timeout: 120000,
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json',
			},
			data: JSON.stringify( {
				urls,
				language,
			} ),
			dataType: 'json',
		} )
			.done( function ( response ) {
				if ( ! response || ! response.results ) {
					return;
				}

				$section.find( '.pwai-url-row' ).each( function () {
					const $row = $( this );
					const url = String(
						$row.find( 'input[type="url"]' ).val() || ''
					).trim();
					const result = response.results[ url ];

					if ( ! url || ! result ) {
						return;
					}

					$row.find( '.pwai-url-status' ).remove();
					$row.find( '.pwai-url-row__inputs' ).append(
						createUrlStatus( result )
					);
					$row.find( '.pwai-url-preview' ).remove();
					$row.append( createUrlPreview( result ) );

					if ( result.error ) {
						$row.find( '.pwai-url-status' )
							.removeClass(
								'notice-success notice-info pwai-url-status--fetched pwai-url-status--pending'
							)
							.addClass( 'notice-error pwai-url-status--error' )
							.attr( 'role', 'alert' )
							.find( 'p' )
							.text( result.error );
					}
				} );

				if ( ! config.urlContent ) {
					config.urlContent = {};
				}
				if ( ! config.urlContent[ language ] ) {
					config.urlContent[ language ] = {};
				}

				$.each( response.results, function ( url, data ) {
					if ( ! data.error ) {
						config.urlContent[ language ][ url ] = data;
					}
				} );
			} )
			.fail( function ( xhr ) {
				showNotice( getAjaxErrorMessage( xhr ), 'error' );
			} )
			.always( function () {
				progress.remove();
				$btn.prop( 'disabled', false ).text( originalText );
			} );
	}

	function syncModelChoices() {
		const $provider = $( '#pwai-ai-provider' );
		const $model = $( '#pwai-ai-model' );

		if ( ! $provider.length || ! $model.length ) {
			return;
		}

		const provider = $provider.val() || '';
		const selectedModel = $model.val() || '';
		let hasVisibleSelection = false;

		$model.find( 'option' ).each( function () {
			const $option = $( this );
			const optionProvider = $option.data( 'provider' ) || '';
			const visible =
				'' === optionProvider ||
				( '' !== provider && optionProvider === provider );

			$option.prop( 'hidden', ! visible );

			if ( visible && $option.val() === selectedModel ) {
				hasVisibleSelection = true;
			}
		} );

		if ( ! hasVisibleSelection ) {
			const $first = $model
				.find( 'option' )
				.filter( function () {
					return ! $( this ).prop( 'hidden' );
				} )
				.first();

			if ( $first.length ) {
				$model.val( $first.val() );
			}
		}
	}

	function bindSettingsUi() {
		$( document ).on( 'change', '#pwai-ai-provider', syncModelChoices );

		$( document ).on( 'click', '.pwai-generate-btn', function () {
			const $btn = $( this );
			const $field = $btn.closest( '.pwai-lang-field' );
			const fieldName = $btn.data( 'field' );
			const language = $btn.data( 'language' ) || '';
			const $textarea = $field.find(
				'textarea[data-field="' + fieldName + '"]'
			);

			if ( $textarea.length ) {
				generateField( fieldName, $textarea, language, $btn );
			}
		} );

		$( document ).on( 'click', '.pwai-generate-all-btn', function () {
			const $btn = $( this );
			const language = $btn.data( 'language' ) || '';
			const $section = $(
				'.pwai-context-section[data-lang="' + language + '"]'
			).first();

			if ( $section.length ) {
				generateAll( language, $section, $btn );
			}
		} );

		$( document ).on( 'click', '.pwai-url-add', function () {
			const $list = $( this )
				.closest( '.pwai-url-section' )
				.find( '.pwai-url-list' );
			$list.append( createUrlRow( $list, '', null ) );
		} );

		$( document ).on( 'click', '.pwai-url-remove', function () {
			const $list = $( this ).closest( '.pwai-url-list' );
			$( this ).closest( '.pwai-url-row' ).remove();

			if ( ! $list.find( '.pwai-url-row' ).length ) {
				$list.append( createUrlRow( $list, '', null ) );
			}
		} );

		$( document ).on( 'click', '.pwai-fetch-all-btn', function () {
			const $btn = $( this );
			const language = $btn.data( 'language' ) || '';
			const $section = $btn.closest( '.pwai-url-section' );

			fetchAllUrls( language, $section, $btn );
		} );

		$( document ).on( 'click', '.pwai-url-preview__toggle', function ( e ) {
			e.preventDefault();

			const $toggle = $( this );
			const $content = $toggle.siblings( '.pwai-url-preview__text' );

			if ( $content.is( ':visible' ) ) {
				$content.slideUp( 150 );
				$toggle.text( config.i18n.showPreview );
			} else {
				$content.slideDown( 150 );
				$toggle.text( config.i18n.hidePreview );
			}
		} );
	}

	$( document ).ready( function () {
		if ( ! config.i18n ) {
			return;
		}

		bindSettingsUi();
		syncModelChoices();
	} );
} )( window.jQuery );
