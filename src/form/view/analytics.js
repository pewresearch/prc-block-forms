/**
 * Funnel analytics for forms: a per-form tracker that decides which events
 * to report, and a batcher that sends them.
 *
 * Nothing here imports WordPress, so the unit tests can drive both with a
 * stub window. `funnel.js` binds them to the Interactivity store.
 *
 * Every event adds one to a daily counter on the server. The tracker sends
 * each event at most once per form per page load, so a counter reads as "page
 * loads where this happened". No field values and no visitor ids leave the
 * page, only stage names and field names.
 */

import stages from '../../../includes/analytics-stages.json';

export const STAGES = Object.keys(stages);

// The most events one request may carry. The server ignores any beyond it.
export const MAX_BATCH = 20;

// How long events wait for company before they are sent.
export const FLUSH_DELAY_MS = 1500;

// A form counts as viewed once this share of it, or of the screen, shows.
const VIEWED_RATIO = 0.5;

/**
 * Whether the reader opted out of tracking, or the page is a preview.
 *
 * @param {Window} win Window to read the browser signals from.
 * @return {boolean} True when nothing should be sent.
 */
export function isTrackingDisabled(win) {
	const nav = win?.navigator || {};
	if (
		'1' === nav.doNotTrack ||
		'1' === win?.doNotTrack ||
		'1' === nav.msDoNotTrack ||
		true === nav.globalPrivacyControl
	) {
		return true;
	}
	const params = new URLSearchParams(win?.location?.search || '');
	return params.has('preview') || params.has('preview_id');
}

/**
 * Whether an IntersectionObserver entry shows enough of the form to call it
 * viewed. A form taller than the screen can never be half visible, so half
 * the screen filled by the form counts too.
 *
 * @param {IntersectionObserverEntry} entry Observer entry.
 * @return {boolean} True when the form is viewed.
 */
export function isFormViewed(entry) {
	if (!entry?.isIntersecting) {
		return false;
	}
	const rootHeight = entry.rootBounds?.height || 0;
	return (
		entry.intersectionRatio >= VIEWED_RATIO ||
		(rootHeight > 0 &&
			entry.intersectionRect.height >= rootHeight * VIEWED_RATIO)
	);
}

/**
 * Create the tracker for one form on one page load.
 *
 * @param {Object}   options
 * @param {number}   options.formPostId Form post ID the events belong to.
 * @param {Function} options.emit       Called with each event to report.
 * @return {Object} Tracker.
 */
export function createFunnelTracker({ formPostId, emit }) {
	const reachedPages = new Set();
	const invalidFields = new Set();
	const outcomes = new Set();
	let viewed = false;
	let started = false;
	let submitted = false;
	let abandoned = false;
	let page = 0;
	let lastField = '';

	const report = (stage, extra = {}) =>
		emit({ form_id: formPostId, stage, ...extra });

	const tracker = {
		/**
		 * The form is on screen.
		 */
		view() {
			if (viewed) {
				return;
			}
			viewed = true;
			report('view');
		},

		/**
		 * The reader touched a field. The first touch starts the form.
		 *
		 * @param {string} field Field name.
		 * @param {number} index Page the field is on.
		 */
		touch(field, index) {
			if (field) {
				lastField = field;
			}
			if (!started) {
				tracker.view();
				started = true;
				report('start');
			}
			tracker.pageReached(index);
		},

		/**
		 * The reader is on a page of the form. Also the page they leave from.
		 *
		 * @param {number} index Zero-based page index.
		 */
		pageReached(index) {
			page = index;
			if (!started || reachedPages.has(index)) {
				return;
			}
			reachedPages.add(index);
			report('page_reached', { page_index: index });
		},

		/**
		 * The reader pressed Submit on the last page.
		 */
		submitAttempt() {
			if (!started) {
				tracker.touch('', page);
			}
			if (submitted) {
				return;
			}
			submitted = true;
			report('submit_attempt');
		},

		/**
		 * Fields the form refused.
		 *
		 * @param {string[]} fields Field names.
		 */
		validationErrors(fields) {
			fields.forEach((field) => {
				if (!field || invalidFields.has(field)) {
					return;
				}
				invalidFields.add(field);
				report('validation_error', { field_name: field });
			});
		},

		/**
		 * The server answered the submission.
		 *
		 * @param {'success'|'error'} kind Outcome.
		 */
		outcome(kind) {
			if (outcomes.has(kind)) {
				return;
			}
			outcomes.add(kind);
			report(kind);
		},

		/**
		 * The reader is leaving. Reports an abandon when they started and never
		 * got the form through.
		 *
		 * @return {boolean} True when an abandon was reported.
		 */
		leave() {
			if (!started || abandoned || outcomes.has('success')) {
				return false;
			}
			abandoned = true;
			report('abandon', {
				page_index: page,
				...(lastField ? { field_name: lastField } : {}),
			});
			return true;
		},
	};

	return tracker;
}

/**
 * Create the queue that sends events. Events wait a moment so one request
 * carries several, and `flush` sends them at once when the page is leaving.
 *
 * @param {Object} options
 * @param {string} options.url   Collect endpoint.
 * @param {Window} options.win   Window with `navigator`, `fetch`, and timers.
 * @param {number} options.delay Milliseconds to wait before sending.
 * @return {{push: Function, flush: Function}} Batcher.
 */
export function createBatcher({ url, win, delay = FLUSH_DELAY_MS }) {
	let queue = [];
	let timer = null;

	const send = (events) => {
		// A string body keeps sendBeacon a simple request. The server reads
		// the JSON from the body whatever content type the browser sets.
		const body = JSON.stringify({ events });
		const beacon = win.navigator?.sendBeacon;
		if (
			typeof beacon === 'function' &&
			beacon.call(win.navigator, url, body)
		) {
			return;
		}
		win.fetch?.(url, {
			method: 'POST',
			body,
			headers: { 'Content-Type': 'application/json' },
			keepalive: true,
			credentials: 'omit',
		})?.catch?.(() => {});
	};

	const flush = () => {
		if (null !== timer) {
			win.clearTimeout?.(timer);
			timer = null;
		}
		while (queue.length > 0) {
			send(queue.slice(0, MAX_BATCH));
			queue = queue.slice(MAX_BATCH);
		}
	};

	return {
		push(event) {
			queue.push(event);
			if (queue.length >= MAX_BATCH) {
				flush();
			} else if (null === timer) {
				timer = win.setTimeout(flush, delay);
			}
		},
		flush,
	};
}
