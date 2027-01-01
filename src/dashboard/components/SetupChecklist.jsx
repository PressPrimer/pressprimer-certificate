/**
 * Setup checklist
 *
 * What a new site still needs before certificates award themselves. The
 * server works out each step and sends none when there is nothing to
 * show; dismissing hides the card for this person for good.
 */

import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import apiFetch from '@wordpress/api-fetch';
import { Button } from 'antd';
import {
	CheckCircleFilled,
	CloseOutlined,
	RightCircleOutlined,
} from '@ant-design/icons';
import LearnMore from '../../shared/components/LearnMore';

const copy = () => ( {
	template: {
		title: __( 'Publish a template', 'pressprimer-certificate' ),
		text: __(
			'Only published templates can award certificates.',
			'pressprimer-certificate'
		),
		action: __( 'Open Templates', 'pressprimer-certificate' ),
		help: 'getting-started',
	},
	trigger: {
		title: __(
			'Connect it to a course or quiz',
			'pressprimer-certificate'
		),
		text: __(
			'Add a trigger in the template’s Award tab, and certificates are awarded automatically.',
			'pressprimer-certificate'
		),
		action: __( 'Edit Template', 'pressprimer-certificate' ),
		help: 'triggers',
	},
	issue: {
		title: __( 'Issue a certificate', 'pressprimer-certificate' ),
		text: __(
			'Choose a template and a person, and they get their certificate by email.',
			'pressprimer-certificate'
		),
		action: __( 'Issue Certificate', 'pressprimer-certificate' ),
		help: 'issuing',
	},
	email: {
		title: __( 'Send yourself a test email', 'pressprimer-certificate' ),
		text: __(
			'Check how the award email looks and that it arrives.',
			'pressprimer-certificate'
		),
		action: __( 'Open Email Settings', 'pressprimer-certificate' ),
		help: 'emails',
	},
	verification: {
		title: __( 'Choose a verification page', 'pressprimer-certificate' ),
		text: __(
			'QR codes and links on certificates open this page.',
			'pressprimer-certificate'
		),
		action: __( 'Open Settings', 'pressprimer-certificate' ),
		help: 'verification',
	},
	'my-certificates': {
		title: __( 'Add a My Certificates page', 'pressprimer-certificate' ),
		text: __(
			'Add the My Certificates block to a page, so learners can find and download their certificates.',
			'pressprimer-certificate'
		),
		action: __( 'Add Page', 'pressprimer-certificate' ),
		help: 'blocks',
	},
} );

/**
 * Setup checklist component.
 *
 * @param {Object} props           Component props.
 * @param {Array}  props.steps     Steps from the server: id, done, url.
 * @param {Object} props.helpLinks Help article addresses by key.
 * @return {JSX.Element|null} Rendered component.
 */
const SetupChecklist = ( { steps = [], helpLinks = {} } ) => {
	const [ hidden, setHidden ] = useState( false );
	const texts = copy();
	const shown = steps.filter( ( step ) => texts[ step.id ] );

	if ( hidden || ! shown.length ) {
		return null;
	}

	const done = shown.filter( ( step ) => step.done ).length;

	const handleDismiss = () => {
		setHidden( true );

		apiFetch( {
			path: '/ppcert/v1/dashboard/checklist/dismiss',
			method: 'POST',
		} ).catch( () => {
			// The card is hidden for this view; it returns next time.
		} );
	};

	return (
		<section
			className="ppcert-dashboard-card ppcert-setup-checklist"
			aria-labelledby="ppcert-setup-checklist-title"
		>
			<button
				type="button"
				className="ppcert-dashboard-email-card__dismiss"
				onClick={ handleDismiss }
				aria-label={ __(
					'Dismiss the setup checklist',
					'pressprimer-certificate'
				) }
			>
				<CloseOutlined />
			</button>

			<h3
				id="ppcert-setup-checklist-title"
				className="ppcert-dashboard-card-title"
			>
				{ __( 'Finish Setting Up', 'pressprimer-certificate' ) }
				<span className="ppcert-setup-checklist__count">
					{ sprintf(
						/* translators: 1: steps done, 2: all steps. */
						__( '%1$d of %2$d done', 'pressprimer-certificate' ),
						done,
						shown.length
					) }
				</span>
			</h3>

			<ul className="ppcert-setup-checklist__steps">
				{ shown.map( ( step ) => {
					const text = texts[ step.id ];

					return (
						<li
							key={ step.id }
							className={ step.done ? 'is-done' : '' }
							data-ppcert-step={ step.id }
						>
							{ step.done ? (
								<CheckCircleFilled aria-hidden="true" />
							) : (
								<RightCircleOutlined aria-hidden="true" />
							) }
							<div className="ppcert-setup-checklist__text">
								<strong>{ text.title }</strong>
								{ step.done ? (
									<span className="screen-reader-text">
										{ __(
											'Done',
											'pressprimer-certificate'
										) }
									</span>
								) : (
									<span>
										{ text.text }{ ' ' }
										<LearnMore
											url={ helpLinks[ text.help ] }
											about={ text.title }
										/>
									</span>
								) }
							</div>
							{ ! step.done && (
								<Button size="small" href={ step.url }>
									{ text.action }
								</Button>
							) }
						</li>
					);
				} ) }
			</ul>
		</section>
	);
};

export default SetupChecklist;
