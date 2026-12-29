/**
 * PressWOW AI — Gutenberg Field Button (`window.pwai.FieldButton`).
 *
 * @package
 */

import { Button, Notice } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import './style.css';

const SVG_ATTRS = {
	xmlns: 'http://www.w3.org/2000/svg',
	viewBox: '0 0 24 24',
	width: 20,
	height: 20,
	'aria-hidden': 'true',
	focusable: 'false',
};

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
			const res = await apiFetch( {
				path: '/pwai/v1/field-generate',
				method: 'POST',
				data: {
					post_id: postId,
					prompt: prompt || '',
					template_path: templatePath || '',
				},
			} );
			if ( res?.value !== null && res?.value !== undefined ) {
				onGenerated( res.value );
			}
		} catch ( err ) {
			setError(
				err?.message || __( 'AI generation failed.', 'presswow-ai' )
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
				{ isLoading ? (
					<svg
						{ ...SVG_ATTRS }
						className="pwai-gutenberg-btn__spinner"
						style={ { fill: 'none', stroke: 'currentColor' } }
						strokeWidth="2"
					>
						<path
							d="M12 2a10 10 0 0 1 10 10"
							strokeLinecap="round"
						/>
					</svg>
				) : (
					<svg
						{ ...SVG_ATTRS }
						style={ { fill: 'currentColor', stroke: 'none' } }
					>
						<path d="M12 2l2.09 6.26L20.18 9l-4.91 4.09L16.54 20 12 16.27 7.46 20l1.27-6.91L3.82 9l6.09-.74z" />
					</svg>
				) }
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
