/**
 * LearnMore - a quiet link to a help article
 *
 * Addresses come from the server (PressPrimer_Certificate_Help), which
 * sends none under white-label branding: no address, no link.
 *
 * @since 2.2.0
 */

import { __ } from '@wordpress/i18n';

/**
 * LearnMore component.
 *
 * @param {Object} props       Component props.
 * @param {string} props.url   Article address; empty renders nothing.
 * @param {string} props.about What the article is about, for screen readers.
 * @return {JSX.Element|null} Link or null.
 */
const LearnMore = ( { url = '', about = '' } ) => {
	if ( ! url ) {
		return null;
	}

	return (
		<a
			className="ppcert-learn-more"
			href={ url }
			target="_blank"
			rel="noopener noreferrer"
			style={ { whiteSpace: 'nowrap' } }
		>
			{ __( 'Learn more', 'pressprimer-certificate' ) }
			<span className="screen-reader-text">
				{ `: ${ about } ` }
				{ __( '(opens in a new tab)', 'pressprimer-certificate' ) }
			</span>
		</a>
	);
};

export default LearnMore;
