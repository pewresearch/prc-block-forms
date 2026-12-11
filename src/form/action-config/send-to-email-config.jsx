/**
 * WordPress Dependencies
 */
import { __ } from '@wordpress/i18n';
import { Notice, TextControl, ToggleControl } from '@wordpress/components';
import { useSelect } from '@wordpress/data';
import { store as blockEditorStore } from '@wordpress/block-editor';

/**
 * Input name of the terms box. Contact capture needs it ticked.
 */
const TERMS_FIELD = 'agreeToTermsAndConditions';

const SUBJECT_TOKENS =
	'%email%, %name%, %form_name%, %site_name%, %page_title%, %date%';

/**
 * Config UI for the Contact Form (sendToEmail) action.
 *
 * @param {Object}   props
 * @param {Object}   props.config    Current action config values.
 * @param {Function} props.setConfig Updates a single config key.
 * @param {string}   props.clientId  The form block's client ID.
 */
export default function SendToEmailConfigComponent({
	config,
	setConfig,
	clientId,
}) {
	const forwardTo = config?.forwardTo ?? '';
	const captureContact = config?.captureContact !== false;

	const hasTermsBox = useSelect(
		(select) => {
			const {
				getClientIdsOfDescendants,
				getBlockName,
				getBlockAttributes,
			} = select(blockEditorStore);
			return getClientIdsOfDescendants([clientId]).some(
				(id) =>
					'prc-block/form-input-checkbox' === getBlockName(id) &&
					TERMS_FIELD === getBlockAttributes(id)?.metadata?.name
			);
		},
		[clientId]
	);
	const subjectTemplate = config?.subjectTemplate ?? '';

	return (
		<>
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				type="email"
				label={__('Forward To', 'form')}
				help={__(
					'Email address where form submissions are sent.',
					'form'
				)}
				value={forwardTo}
				onChange={(value) => setConfig('forwardTo', value)}
			/>
			<ToggleControl
				__nextHasNoMarginBottom
				label={__('Save the sender as a contact', 'prc-block-forms')}
				help={__(
					'After the email sends, the sender is saved as an unverified contact if they ticked the terms box.',
					'prc-block-forms'
				)}
				checked={captureContact}
				onChange={(value) => setConfig('captureContact', value)}
			/>
			{captureContact && !hasTermsBox && (
				<Notice status="warning" isDismissible={false}>
					{__(
						'This form has no terms box, so it saves no contacts. Insert the "Terms and privacy agreement" pattern.',
						'prc-block-forms'
					)}
				</Notice>
			)}
			<TextControl
				__next40pxDefaultSize
				__nextHasNoMarginBottom
				label={__('Subject line', 'form')}
				help={
					<>
						{__(
							'Subject line of the email sent to staff. Leave empty to use the default, "New Form Submission from: {form name}".',
							'form'
						)}{' '}
						{__('Tokens:', 'form')} {SUBJECT_TOKENS}.{' '}
						{__(
							'Any other field on this form works as a token named after the field. Unknown tokens are left out.',
							'form'
						)}
					</>
				}
				placeholder="New contact form from - %email%"
				value={subjectTemplate}
				onChange={(value) => setConfig('subjectTemplate', value)}
			/>
		</>
	);
}
