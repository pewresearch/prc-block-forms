/**
 * WordPress Dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice, SelectControl } from '@wordpress/components';

/**
 * Active access groups, printed by prc-user-accounts in the block editor.
 *
 * @return {Array<{id: string, label: string, status: string}>} Groups.
 */
function activeGroups() {
	const groups = window.prcAccessGroups?.groups;
	return Array.isArray(groups)
		? groups.filter((group) => 'active' === group.status)
		: [];
}

/**
 * Config UI for the Request Access (requestAccess) action.
 *
 * @param {Object}   props
 * @param {Object}   props.config    Current action config values.
 * @param {Function} props.setConfig Updates a single config key.
 */
export default function RequestAccessConfigComponent({ config, setConfig }) {
	const groupId = config?.groupId ?? '';
	const groups = activeGroups();

	if (!groups.length) {
		return (
			<Notice status="warning" isDismissible={false}>
				{__(
					'There are no active access groups. Create one under Accounts → Access Groups.',
					'prc-block-forms'
				)}
			</Notice>
		);
	}

	return (
		<SelectControl
			__next40pxDefaultSize
			__nextHasNoMarginBottom
			label={__('Access group', 'prc-block-forms')}
			help={__(
				'Approvers for this group review each request.',
				'prc-block-forms'
			)}
			value={groupId}
			options={[
				{ value: '', label: __('Select a group', 'prc-block-forms') },
				...groups.map((group) => ({
					value: group.id,
					label: group.label,
				})),
			]}
			onChange={(value) => setConfig('groupId', value)}
		/>
	);
}
