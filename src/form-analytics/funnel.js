/**
 * WordPress Dependencies
 */
import { __, sprintf } from '@wordpress/i18n';

export const RANGES = [7, 30, 90];

/**
 * A fraction as a whole-number percent, or an em dash when there is no data.
 *
 * @param {number|null|undefined} value Fraction between 0 and 1.
 * @return {string} Text such as "42%".
 */
export function formatPercent(value) {
	if (null === value || undefined === value) {
		return '\u2014';
	}
	return `${Math.round(value * 100)}%`;
}

/**
 * The funnel as bars: view, start, each page reached, submit, success.
 *
 * Page 1 equals the start count by design, so it is left out and the
 * funnel does not list the same number twice.
 *
 * @param {Object} report Report from the analytics endpoint.
 * @return {Array<{key: string, label: string, count: number, share: number}>} Rows; share is count relative to views.
 */
export function buildFunnelRows(report) {
	const totals = report?.totals ?? {};
	const pages = (report?.pages ?? []).filter(
		({ page_index: index }) => index > 0
	);

	const rows = [
		{
			key: 'view',
			label: __('Viewed', 'prc-block-forms'),
			count: totals.view ?? 0,
		},
		{
			key: 'start',
			label: __('Started', 'prc-block-forms'),
			count: totals.start ?? 0,
		},
		...pages.map(({ page_index: index, reached }) => ({
			key: `page-${index}`,
			/* translators: %d: page number of the form. */
			label: sprintf(__('Reached page %d', 'prc-block-forms'), index + 1),
			count: reached,
		})),
		{
			key: 'submit',
			label: __('Tried to submit', 'prc-block-forms'),
			count: totals.submit_attempt ?? 0,
		},
		{
			key: 'success',
			label: __('Completed', 'prc-block-forms'),
			count: totals.success ?? 0,
		},
	];

	const top = Math.max(1, ...rows.map(({ count }) => count));
	return rows.map((row) => ({ ...row, share: row.count / top }));
}
