/**
 * PressWOW AI — Field Button JavaScript.
 *
 * Adds a delegated click handler for `.pwai-field-btn` buttons
 * that trigger AI content generation for individual editor fields.
 *
 * Expects `window.pwaiFieldButton` to be set via wp_localize_script.
 *
 * @param {Object} $ jQuery.
 * @package
 */
( function ( $ ) {
	'use strict';

	const config = window.pwaiFieldButton || {};

	/**
	 * Extract a user-facing error message from an AJAX failure.
	 *
	 * @param {Object} xhr The jqXHR object.
	 * @return {string} Error message.
	 */
	function getErrorMessage( xhr ) {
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

	/**
	 * Show an inline error message after the button.
	 *
	 * The error auto-removes after 5 seconds.
	 *
	 * @param {Object} $btn    The button element.
	 * @param {string} message The error text to display.
	 */
	function showInlineError( $btn, message ) {
		$btn.siblings( '.pwai-field-btn-error' ).remove();

		const $error = $(
			'<span class="notice notice-error inline pwai-field-btn-error" role="alert">'
		).append( $( '<span>' ).text( message ) );

		$btn.after( $error );

		setTimeout( function () {
			$error.fadeOut( 300, function () {
				$error.remove();
			} );
		}, 5000 );
	}

	/**
	 * Handle a field button click.
	 *
	 * Reads data attributes from the button, fires a REST API request,
	 * and populates the target field with the generated value.
	 *
	 * @param {Event}  e    The click event.
	 * @param {Object} $btn The clicked button element.
	 */
	function handleClick( e, $btn ) {
		e.preventDefault();

		// Prevent double-click.
		if ( $btn.prop( 'disabled' ) ) {
			return;
		}

		const postId = parseInt( $btn.attr( 'data-pwai-post-id' ), 10 );
		const prompt = $btn.attr( 'data-pwai-prompt' ) || '';
		const template = $btn.attr( 'data-pwai-template' ) || '';
		const templatePath = $btn.attr( 'data-pwai-template-path' ) || '';
		const target = $btn.attr( 'data-pwai-target' );
		const image = parseInt( $btn.attr( 'data-pwai-image' ), 10 ) || 0;

		if (
			! postId ||
			( ! prompt && ! template && ! templatePath ) ||
			! target
		) {
			return;
		}

		const $icon = $btn.find( '.dashicons' );

		// Show loading state.
		$btn.prop( 'disabled', true );
		$btn.siblings( '.pwai-field-btn-error' ).remove();
		$icon
			.removeClass( 'dashicons-star-filled' )
			.addClass( 'dashicons-update pwai-field-btn--spinning' );

		$.ajax( {
			url: config.restUrl + 'field-generate',
			method: 'POST',
			timeout: 150000,
			headers: {
				'X-WP-Nonce': config.nonce,
				'Content-Type': 'application/json',
			},
			data: JSON.stringify( {
				post_id: postId,
				prompt,
				template,
				template_path: templatePath,
				image,
			} ),
			dataType: 'json',
		} )
			.done( function ( response ) {
				if (
					response &&
					response.value !== null &&
					response.value !== undefined
				) {
					const $target = $( target );

					if ( $target.length ) {
						$target
							.val( response.value )
							.trigger( 'change' )
							.trigger( 'blur' );
					}
				}
			} )
			.fail( function ( xhr ) {
				showInlineError( $btn, getErrorMessage( xhr ) );
			} )
			.always( function () {
				$btn.prop( 'disabled', false );
				$icon
					.removeClass( 'dashicons-update pwai-field-btn--spinning' )
					.addClass( 'dashicons-star-filled' );
			} );
	}

	/**
	 * Inject the Quick Edit AI button when WordPress opens an inline edit row.
	 */
	function initQuickEdit() {
		const $template = $( '#pwai-quick-edit-button-template' );

		if (
			! $template.length ||
			! window.inlineEditPost ||
			typeof window.inlineEditPost.edit !== 'function' ||
			window.inlineEditPost.pwaiWrapped
		) {
			return;
		}

		const origEdit = window.inlineEditPost.edit;

		window.inlineEditPost.edit = function ( id, ...rest ) {
			origEdit.apply( this, [ id, ...rest ] );

			let postId = id;
			if ( typeof postId === 'object' ) {
				postId = this.getId( postId );
			}

			if ( ! postId ) {
				return;
			}

			const $editRow = $( '#edit-' + postId );
			const $titleInput = $editRow
				.find( 'input[name="post_title"]' )
				.first();

			if (
				$titleInput.length &&
				! $editRow.find( '.pwai-field-btn' ).length
			) {
				$titleInput.after( $template.html() );
			}

			$editRow
				.find( '.pwai-field-btn' )
				.attr( 'data-pwai-post-id', postId );
		};

		window.inlineEditPost.pwaiWrapped = true;
	}

	/**
	 * Initialize delegated click handler on document ready.
	 */
	$( document ).ready( function () {
		initQuickEdit();

		if ( ! config.restUrl || ! config.nonce ) {
			return;
		}

		$( document ).on( 'click', '.pwai-field-btn', function ( e ) {
			handleClick( e, $( this ) );
		} );
	} );
} )( window.jQuery );
