import { store } from '@wordpress/interactivity';

const READER_STORES = [
	'prc-user-accounts/controller',
	'prc-user-accounts/content-gate',
];

/**
 * The reader headers of a signed-in reader, from the User Accounts
 * controller or content-gate store, as the Subscription Center sends them. The server
 * confirms the reader and skips the confirmation email when the typed
 * address is the reader's own. Without User Accounts on the page, or without
 * a reader, there are none, and the request is a signed-out signup.
 *
 * @return {Object} `X-PRC-User-Id` and `X-PRC-User-Token`, or an empty object.
 */
export function readerHeaders() {
	for (const namespace of READER_STORES) {
		try {
			const headers = store(namespace)?.actions?.getUserHeaders?.();
			if (headers?.['X-PRC-User-Id'] && headers?.['X-PRC-User-Token']) {
				return {
					'X-PRC-User-Id': headers['X-PRC-User-Id'],
					'X-PRC-User-Token': headers['X-PRC-User-Token'],
				};
			}
		} catch {
			// A page without this store has no reader in it.
		}
	}
	return {};
}

/**
 * The signed-in reader's ID, read from store state so a getter or watch that
 * calls it runs again when the controller signs the reader in or out.
 *
 * @return {string} The reader ID, or an empty string without a signed-in reader.
 */
export function readerId() {
	for (const namespace of READER_STORES) {
		try {
			const { uid, token } = store(namespace).state;
			if (uid && token) {
				return String(uid);
			}
		} catch {
			// A page without this store has no reader in it.
		}
	}
	return '';
}
