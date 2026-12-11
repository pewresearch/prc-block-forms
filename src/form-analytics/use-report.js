/**
 * WordPress Dependencies
 */
import apiFetch from '@wordpress/api-fetch';
import { useEffect, useState } from '@wordpress/element';
import { addQueryArgs } from '@wordpress/url';
import { __ } from '@wordpress/i18n';

/**
 * Load a form's funnel report for the last N days.
 *
 * @param {number} formId Form post ID.
 * @param {number} days   Window length in days, counting today.
 * @return {{report: Object|null, isLoading: boolean, error: string}} Fetch state.
 */
export default function useReport(formId, days) {
	const [state, setState] = useState({
		report: null,
		isLoading: true,
		error: '',
	});

	useEffect(() => {
		if (!formId) {
			return undefined;
		}

		let ignore = false;

		setState((current) => ({ ...current, isLoading: true, error: '' }));
		apiFetch({
			path: addQueryArgs(`/prc-api/v3/form/analytics/${formId}`, {
				days,
			}),
		})
			.then((report) => {
				if (!ignore) {
					setState({ report, isLoading: false, error: '' });
				}
			})
			.catch((error) => {
				if (!ignore) {
					setState({
						report: null,
						isLoading: false,
						error:
							error?.message ||
							__('Could not load analytics.', 'prc-block-forms'),
					});
				}
			});

		return () => {
			ignore = true;
		};
	}, [formId, days]);

	return state;
}
