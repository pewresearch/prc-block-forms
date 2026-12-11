/**
 * WordPress Dependencies
 */
import { store, getContext } from '@wordpress/interactivity';

import { readerId } from './reader';
import {
	CONFIRM_INBOX,
	LOAD_FAILED,
	UNAVAILABLE,
	changeSubscription,
	errorMessage,
	fetchSubscriptions,
	resultMessage,
} from './subscription-toggle';

const FORM_NAMESPACE = 'prc-block/form';

/** The reader whose subscriptions the page last asked for. */
let requestedFor = '';

/**
 * The Subscription Center list ID the server matched to a form.
 *
 * @param {Object} formContext The form's interactivity context.
 * @return {string} The list ID, or an empty string for a form with no match.
 */
function termIdOf(formContext) {
	return String(formContext?.actionConfig?.subscriptionTermId ?? '');
}

/**
 * Whether a form shows the switch in place of its fields: the server matched
 * it to a list and the reader is signed in.
 *
 * @param {Object} formContext The form's interactivity context.
 * @return {boolean} True when the form is in switch mode.
 */
export function isSubscriptionToggleForm(formContext) {
	return '' !== termIdOf(formContext) && '' !== readerId();
}

const { state, actions } = store('prc-block/form-subscription-toggle', {
	state: {
		/** Subscription Center status per list ID, for a signed-in reader. */
		statuses: {},
		loaded: false,
		loadError: '',
		mailchimpAvailable: true,
		get isReaderSignedIn() {
			return '' !== readerId();
		},
		get canChange() {
			return state.loaded && state.mailchimpAvailable;
		},
		get status() {
			return (
				state.statuses[termIdOf(getContext(FORM_NAMESPACE))] ||
				'unsubscribed'
			);
		},
		get isOn() {
			return 'subscribed' === state.status;
		},
		get isLocked() {
			return !state.canChange || !!getContext().busy;
		},
		get statusText() {
			if (state.loadError) {
				return state.loadError;
			}
			if (!state.loaded) {
				return 'Loading…';
			}
			if (!state.mailchimpAvailable) {
				return UNAVAILABLE;
			}
			if ('pending' === state.status) {
				return CONFIRM_INBOX;
			}
			return state.isOn ? 'Subscribed' : 'Not subscribed';
		},
	},
	actions: {
		/**
		 * Read the signed-in reader's subscriptions once per reader.
		 */
		*load() {
			const reader = readerId();
			if (!reader || reader === requestedFor) {
				return;
			}
			requestedFor = reader;
			const { status, body } = yield fetchSubscriptions();
			if (reader !== requestedFor) {
				return;
			}
			if (200 !== status) {
				state.loadError = body?.message || LOAD_FAILED;
				return;
			}
			state.loadError = '';
			state.mailchimpAvailable = false !== body.mailchimpAvailable;
			state.statuses = body.lists || {};
			state.loaded = true;
		},
		/**
		 * Subscribe the signed-in reader to the form's list, or unsubscribe
		 * them. The server uses the email of the account, not a typed one.
		 */
		*toggle() {
			const termId = termIdOf(getContext(FORM_NAMESPACE));
			if (!termId || state.isLocked) {
				return;
			}
			const context = getContext();
			const subscribed = 'subscribed' !== state.statuses[termId];
			context.busy = true;
			context.message = '';

			const { status, body } = yield changeSubscription(
				termId,
				subscribed
			);
			context.busy = false;

			if (200 !== status && 202 !== status) {
				context.message = errorMessage(status, body);
				return;
			}
			state.statuses = {
				...state.statuses,
				...body.lists,
				[termId]: body.status,
			};
			context.message = resultMessage(body.status);
		},
	},
	callbacks: {
		/**
		 * Load the reader's subscriptions when they sign in, and forget them
		 * when they sign out.
		 */
		loadWhenSignedIn: () => {
			if (readerId()) {
				actions.load();
				return;
			}
			requestedFor = '';
			state.loaded = false;
			state.statuses = {};
		},
	},
});
