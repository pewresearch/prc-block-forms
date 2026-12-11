import { readerHeaders } from './reader';

const ROUTE = '/prc-api/v3/user-accounts/subscriptions';

export const UNAVAILABLE = "We can't change subscriptions right now.";
export const LOAD_FAILED =
	"We can't load your subscription right now. Try again later.";
export const CONFIRM_INBOX = 'Check your inbox to confirm.';
const BOUNCED = 'This address bounced. Contact us to fix it.';

/**
 * Call a Subscription Center route as the signed-in reader.
 *
 * @param {string} path    Route path.
 * @param {Object} options apiFetch options.
 * @return {Promise<{status: number, body: Object}>} HTTP status (0 on a network error) and JSON body.
 */
async function send(path, options = {}) {
	try {
		const response = await window.wp.apiFetch({
			path,
			headers: readerHeaders(),
			parse: false,
			...options,
		});
		return { status: response.status, body: await response.json() };
	} catch (error) {
		if (error instanceof window.Response) {
			return {
				status: error.status,
				body: await error.json().catch(() => ({})),
			};
		}
		return { status: 0, body: {} };
	}
}

/**
 * Read every list's status for the signed-in reader.
 *
 * @return {Promise<{status: number, body: Object}>} `{ mailchimpAvailable, lists }` on 200.
 */
export function fetchSubscriptions() {
	return send(ROUTE);
}

/**
 * Subscribe the signed-in reader to a list, or unsubscribe them. The server
 * uses the email of the verified account, never an address from the page.
 *
 * @param {string}  termId     Subscription Center list ID.
 * @param {boolean} subscribed True to subscribe, false to unsubscribe.
 * @return {Promise<{status: number, body: Object}>} `{ termId, status, lists }` on 200 and 202.
 */
export function changeSubscription(termId, subscribed) {
	return send(`${ROUTE}/${termId}`, {
		method: 'PUT',
		data: { subscribed },
	});
}

/**
 * The line a reader sees when a change fails.
 *
 * @param {number} status HTTP status.
 * @param {Object} body   JSON body.
 * @return {string} Message.
 */
export function errorMessage(status, body) {
	if (409 === status) {
		return BOUNCED;
	}
	return body?.message || UNAVAILABLE;
}

/**
 * The line a reader sees after a change.
 *
 * @param {string} status `subscribed`, `pending` or `unsubscribed`.
 * @return {string} Message.
 */
export function resultMessage(status) {
	if ('pending' === status) {
		return CONFIRM_INBOX;
	}
	return 'subscribed' === status
		? 'You are subscribed.'
		: 'You are unsubscribed.';
}
