/**
 * Milestone email ask (2.2, Feature 2.2-006)
 *
 * Drawn inside the notice PHP prints once the site has issued 10
 * certificates. Who sees it, and when, is decided on the server.
 * Closing it hides it for good without answering the ask.
 */

import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { CloseOutlined } from '@ant-design/icons';
import EmailOptinAsk from '../../shared/components/EmailOptinAsk';

/**
 * Milestone notice component.
 *
 * @param {Object}   props            Component props.
 * @param {string}   props.title      The milestone reached.
 * @param {string}   props.privacyUrl Privacy policy URL.
 * @param {Function} props.onClose    Removes the notice.
 * @return {JSX.Element} Rendered component.
 */
const MilestoneNotice = ( { title, privacyUrl, onClose } ) => {
	const [ answered, setAnswered ] = useState( false );

	const handleClose = () => {
		if ( ! answered ) {
			apiFetch( {
				path: '/ppcert/v1/email-optin',
				method: 'POST',
				data: { decision: 'dismiss', source: 'milestone' },
			} ).catch( () => {
				// The notice is already gone from this page; it returns
				// on the next one.
			} );
		}

		onClose();
	};

	return (
		<>
			<button
				type="button"
				className="ppcert-milestone-notice__close"
				onClick={ handleClose }
				aria-label={ __(
					'Dismiss this notice',
					'pressprimer-certificate'
				) }
			>
				<CloseOutlined />
			</button>

			<h2 className="ppcert-milestone-notice__title">{ title }</h2>

			<EmailOptinAsk
				source="milestone"
				privacyUrl={ privacyUrl }
				onAnswered={ () => setAnswered( true ) }
			/>
		</>
	);
};

export default MilestoneNotice;
