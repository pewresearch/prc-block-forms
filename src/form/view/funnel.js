/**
 * Binds the funnel tracker in `analytics.js` to the `prc-block/form`
 * Interactivity store. Every function is a no-op for forms that are not
 * tracked: no form post, no endpoint, Do Not Track, or a preview.
 */

/**
 * WordPress Dependencies
 */
import { getConfig } from '@wordpress/interactivity';

/**
 * Internal Dependencies
 */
import {
	FLUSH_DELAY_MS,
	createBatcher,
	createFunnelTracker,
	isFormViewed,
	isTrackingDisabled,
} from './analytics';

const NAMESPACE = 'prc-block/form';

// Trackers live outside the Interactivity context: the context is a reactive
// proxy, and a tracker holds timers and sets that do not belong in it.
const trackers = new Map();
let batcher = null;

const trackerKey = (context) => context.instanceId ?? context.formId;

function getBatcher(url) {
	if (!batcher) {
		batcher = createBatcher({ url, win: window, delay: FLUSH_DELAY_MS });
	}
	return batcher;
}

/**
 * Zero-based page the reader is on. Forms without pages are page 0.
 *
 * @param {Object} context Form interactivity context.
 * @return {number} Page index.
 */
export function pageIndexOf(context) {
	const { formPages, activePage } = context;
	if (!Array.isArray(formPages)) {
		return 0;
	}
	return Math.max(0, formPages.indexOf(activePage));
}

/**
 * Start tracking a form. Call once when the form mounts.
 *
 * @param {HTMLElement} formEl  Form element.
 * @param {Object}      context Form interactivity context.
 * @return {Function|undefined} Cleanup that stops tracking, or nothing when the form is not tracked.
 */
export function startFunnel(formEl, context) {
	const url = getConfig(NAMESPACE)?.analyticsUrl;
	const { formPostId } = context;
	if (!url || !formPostId || !formEl || isTrackingDisabled(window)) {
		return undefined;
	}

	const queue = getBatcher(url);
	const tracker = createFunnelTracker({
		formPostId,
		emit: (event) => queue.push(event),
	});
	trackers.set(trackerKey(context), tracker);

	const onFieldEvent = (event) => {
		const field = event.target;
		if (
			!field?.matches?.(
				'input:not([type="hidden"]):not([type="submit"]), select, textarea'
			)
		) {
			return;
		}
		tracker.touch(field.name || '', pageIndexOf(context));
	};
	const leave = () => {
		tracker.leave();
		queue.flush();
	};
	const onVisibilityChange = () => {
		if ('hidden' === document.visibilityState) {
			leave();
		}
	};

	formEl.addEventListener('focusin', onFieldEvent);
	formEl.addEventListener('input', onFieldEvent);
	formEl.addEventListener('change', onFieldEvent);
	window.addEventListener('pagehide', leave);
	document.addEventListener('visibilitychange', onVisibilityChange);

	let observer = null;
	if ('function' === typeof window.IntersectionObserver) {
		observer = new window.IntersectionObserver(
			(entries) => {
				if (entries.some(isFormViewed)) {
					tracker.view();
					observer.disconnect();
				}
			},
			{ threshold: Array.from({ length: 21 }, (_, i) => i / 20) }
		);
		observer.observe(formEl);
	} else {
		tracker.view();
	}

	return () => {
		observer?.disconnect();
		formEl.removeEventListener('focusin', onFieldEvent);
		formEl.removeEventListener('input', onFieldEvent);
		formEl.removeEventListener('change', onFieldEvent);
		window.removeEventListener('pagehide', leave);
		document.removeEventListener('visibilitychange', onVisibilityChange);
		trackers.delete(trackerKey(context));
	};
}

/**
 * The reader moved to a page of the form, forward or back.
 *
 * @param {Object} context Form interactivity context.
 */
export function trackPageReached(context) {
	trackers.get(trackerKey(context))?.pageReached(pageIndexOf(context));
}

/**
 * The reader pressed Submit on the last page.
 *
 * @param {Object} context Form interactivity context.
 */
export function trackSubmitAttempt(context) {
	trackers.get(trackerKey(context))?.submitAttempt();
}

/**
 * The form refused these fields.
 *
 * @param {Object}   context Form interactivity context.
 * @param {string[]} names   Field names.
 */
export function trackValidationErrors(context, names) {
	trackers.get(trackerKey(context))?.validationErrors(names);
}

/**
 * The submission finished.
 *
 * @param {Object} context Form interactivity context.
 * @param {string} phase   `success` or `error`.
 */
export function trackOutcome(context, phase) {
	if ('success' === phase || 'error' === phase) {
		trackers.get(trackerKey(context))?.outcome(phase);
	}
}
