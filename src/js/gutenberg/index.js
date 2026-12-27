/**
 * PressWOW AI — Gutenberg Field Button.
 *
 * Shared React component for AI-powered field generation in the
 * WordPress block editor. Any Gutenberg sidebar can import this
 * component via `window.pwai.FieldButton`.
 *
 * @package
 */

import { Button, Notice } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.css';

/**
 * AI star icon SVG.
 */
const AiIcon = () => (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="20"
		height="20"
		fill="currentColor"
	>
		<path d="M12 2l2.09 6.26L20.18 9l-4.91 4.09L16.54 20 12 16.27 7.46 20l1.27-6.91L3.82 9l6.09-.74z" />
	</svg>
);

/**
 * Spinner icon for loading state.
 */
const SpinnerIcon = () => (
	<svg
		className="pwai-gutenberg-btn__spinner"
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="20"
		height="20"
		fill="none"
		stroke="currentColor"
		strokeWidth="2"
	>
		<path d="M12 2a10 10 0 0 1 10 10" strokeLinecap="round" />
	</svg>
);

/**
 * PwaiFieldButton — Reusable AI generation button for Gutenberg sidebars.
 *
 * @param {Object}                          props                Component props.
 * @param {number}                          props.postId         The post ID for context.
 * @param {string}                          [props.prompt]       Task instruction for the AI.
 * @param {string}                          [props.templatePath] Slash-prefixed path relative to WP_CONTENT_DIR without .md.
 * @param {(...args: unknown[]) => unknown} props.onGenerated    Callback receiving the generated text value.
 * @param {boolean}                         [props.disabled]     Optional external disable flag.
 */
const PwaiFieldButton = ( {
	postId,
	prompt,
	templatePath,
	onGenerated,
	disabled,
} ) => {
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );

	const handleClick = async () => {
		if ( isLoading || ! postId || ( ! prompt && ! templatePath ) ) {
			return;
		}

		setIsLoading( true );
		setError( null );

		try {
			const response = await apiFetch( {
				path: '/pwai/v1/field-generate',
				method: 'POST',
				data: {
					post_id: postId,
					prompt,
					template_path: templatePath,
				},
			} );

			if ( response?.value !== null && response?.value !== undefined ) {
				onGenerated( response.value );
			}
		} catch ( err ) {
			setError(
				err.message || __( 'AI generation failed.', 'presswow-ai' )
			);
		} finally {
			setIsLoading( false );
		}
	};

	return (
		<div className="pwai-gutenberg-btn-wrap">
			<Button
				className="pwai-gutenberg-btn"
				variant="secondary"
				onClick={ handleClick }
				disabled={ disabled || isLoading }
				label={ __( 'Generate with AI', 'presswow-ai' ) }
				showTooltip
				size="small"
			>
				{ isLoading ? <SpinnerIcon /> : <AiIcon /> }
			</Button>
			{ error && (
				<Notice
					status="error"
					isDismissible={ false }
					className="pwai-gutenberg-btn__error"
				>
					{ error }
				</Notice>
			) }
		</div>
	);
};

window.pwai = window.pwai || {};
window.pwai.FieldButton = PwaiFieldButton;
