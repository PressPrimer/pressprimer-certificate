/**
 * My Certificates block
 *
 * The [ppcert_my_certificates] equivalent (shortcode/block parity
 * rule): a dynamic block whose server render wraps the shortcode
 * handler. Every shortcode attribute has its control here: show_status
 * is "Show status filter" (2.2).
 *
 * @package
 * @since 1.0.0
 */

import { registerBlockType } from '@wordpress/blocks';
import { InspectorControls, useBlockProps } from '@wordpress/block-editor';
import { PanelBody, Placeholder, ToggleControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * Award ribbon icon
 */
const awardIcon = (
	<svg
		xmlns="http://www.w3.org/2000/svg"
		viewBox="0 0 24 24"
		width="24"
		height="24"
	>
		<path
			fill="currentColor"
			d="M12 2a7 7 0 0 0-4 12.74V22l4-2 4 2v-7.26A7 7 0 0 0 12 2zm0 2a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6z"
		/>
	</svg>
);

/**
 * Edit component: the settings and a static preview of the list
 *
 * @param {Object}   props               Block props.
 * @param {Object}   props.attributes    Attributes.
 * @param {Function} props.setAttributes Setter.
 * @return {JSX.Element} Block edit component.
 */
function Edit( { attributes, setAttributes } ) {
	const blockProps = useBlockProps();

	return (
		<div { ...blockProps }>
			<InspectorControls>
				<PanelBody
					title={ __( 'Settings', 'pressprimer-certificate' ) }
				>
					<ToggleControl
						label={ __(
							'Show status filter',
							'pressprimer-certificate'
						) }
						help={ __(
							'Lets visitors filter by valid or expired, and sort by expiry date. Turn it off if your certificates never expire.',
							'pressprimer-certificate'
						) }
						checked={ false !== attributes.showStatus }
						onChange={ ( showStatus ) =>
							setAttributes( { showStatus } )
						}
						__nextHasNoMarginBottom
					/>
				</PanelBody>
			</InspectorControls>
			<Placeholder
				icon={ awardIcon }
				label={ __( 'My Certificates', 'pressprimer-certificate' ) }
				instructions={ __(
					'Logged-in visitors see their earned certificates here: name, earned date, expiry, verification, and PDF download.',
					'pressprimer-certificate'
				) }
			>
				<div
					style={ {
						width: '100%',
						border: '1px solid #dcdcde',
						borderRadius: '8px',
						padding: '12px 16px',
						background: '#fff',
					} }
				>
					<strong>
						{ __( 'Certificate name', 'pressprimer-certificate' ) }
					</strong>
					<div style={ { color: '#50575e', fontSize: '13px' } }>
						{ __(
							'Earned date - Expires date - Verify - Download PDF',
							'pressprimer-certificate'
						) }
					</div>
				</div>
			</Placeholder>
		</div>
	);
}

registerBlockType( 'pressprimer-certificate/my-certificates', {
	apiVersion: 3,
	title: __( 'My Certificates', 'pressprimer-certificate' ),
	description: __(
		"Lists the logged-in visitor's earned certificates with verification and download links.",
		'pressprimer-certificate'
	),
	category: 'pressprimer-certificate',
	icon: awardIcon,
	supports: {
		html: false,
		align: true,
	},
	attributes: {
		showStatus: { type: 'boolean', default: true },
	},
	edit: Edit,
	// Dynamic block: output comes from the server render callback.
	save: () => null,
} );
