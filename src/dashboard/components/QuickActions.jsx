/**
 * Quick actions - shortcuts to the key tasks
 *
 * Each action renders only when the viewer holds its capability (the
 * dashboard itself needs only ppcert_view_certificates).
 */

import { __ } from '@wordpress/i18n';
import { Button } from 'antd';
import {
	PlusOutlined,
	UnorderedListOutlined,
	SettingOutlined,
	PlayCircleOutlined,
	ReadOutlined,
} from '@ant-design/icons';

/**
 * Quick actions component.
 *
 * @param {Object} props         Component props.
 * @param {Object} props.urls    URL mappings for actions.
 * @param {Object} props.caps    Capability flags for the viewer.
 * @param {string} props.helpUrl Knowledge Base address; empty hides its button.
 * @return {JSX.Element} Rendered component.
 */
const QuickActions = ( { urls = {}, caps = {}, helpUrl = '' } ) => {
	const actions = [
		{
			key: 'create_template',
			label: __( 'Create a Template', 'pressprimer-certificate' ),
			icon: <PlusOutlined />,
			url: urls.create_template,
			type: 'primary',
			visible: !! caps.manage_templates,
		},
		{
			// One row covers both tasks - the Certificates screen
			// carries the Issue button (Ryan, 2026-07-26: saves
			// vertical space over a separate Issue action).
			key: 'certificates',
			label: __(
				'View and Issue Certificates',
				'pressprimer-certificate'
			),
			icon: <UnorderedListOutlined />,
			url: urls.certificates,
			type: 'default',
			visible: true,
		},
		{
			key: 'settings',
			label: __( 'Open Settings', 'pressprimer-certificate' ),
			icon: <SettingOutlined />,
			url: urls.settings,
			type: 'default',
			visible: !! caps.manage_settings,
		},
	].filter( ( action ) => action.visible && action.url );

	// The setup tour bundle loads alongside the dashboard and exposes
	// its relaunch global; without it there is nothing to replay.
	const canReplayTour = typeof window.ppcertLaunchOnboarding === 'function';

	return (
		<div className="ppcert-dashboard-card">
			<h3 className="ppcert-dashboard-card-title">
				{ __( 'Quick Actions', 'pressprimer-certificate' ) }
			</h3>
			<div className="ppcert-quick-actions">
				{ actions.map( ( action ) => (
					<Button
						key={ action.key }
						type={ action.type }
						icon={ action.icon }
						href={ action.url }
						block
						className="ppcert-quick-action-button"
					>
						{ action.label }
					</Button>
				) ) }
				{ canReplayTour && (
					<Button
						type="default"
						icon={ <PlayCircleOutlined /> }
						onClick={ () => window.ppcertLaunchOnboarding() }
						block
						className="ppcert-quick-action-button"
					>
						{ __(
							'Watch Onboarding Tour',
							'pressprimer-certificate'
						) }
					</Button>
				) }
				{ helpUrl && (
					<Button
						type="default"
						icon={ <ReadOutlined /> }
						href={ helpUrl }
						target="_blank"
						rel="noopener noreferrer"
						block
						className="ppcert-quick-action-button"
					>
						{ __( 'Knowledge Base', 'pressprimer-certificate' ) }
						<span className="screen-reader-text">
							{ __(
								'(opens in a new tab)',
								'pressprimer-certificate'
							) }
						</span>
					</Button>
				) }
			</div>
		</div>
	);
};

export default QuickActions;
