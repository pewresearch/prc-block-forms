/**
 * Field module: JS parts of the Forms list fields that `Form_List` declares in PHP.
 */
import { Button } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { inbox } from '@wordpress/icons';

const PAGE_EXTRA_EVENT = 'prcWpAdminDataview.pageExtra';

function openResponses(item) {
	window.dispatchEvent(
		new CustomEvent(PAGE_EXTRA_EVENT, {
			detail: { type: 'form-responses', payload: item },
		})
	);
}

export default {
	responses: {
		getValue: ({ item }) => item?.responses ?? 0,
		render: ({ item }) => {
			const count = item?.responses ?? 0;
			return (
				<Button
					icon={inbox}
					text={count.toLocaleString()}
					size="compact"
					variant="tertiary"
					label={sprintf(
						/* translators: %d: number of responses */
						__('Review %d responses', 'prc-block-forms'),
						count
					)}
					disabled={!count}
					onClick={(event) => {
						event.stopPropagation();
						if (count) {
							openResponses(item);
						}
					}}
				/>
			);
		},
	},
	unread: {
		getValue: ({ item }) => item?.unread ?? 0,
		render: ({ item }) => (
			<span
				className={
					item?.unread
						? 'prc-forms-library__unread is-unread'
						: 'prc-forms-library__unread'
				}
			>
				{(item?.unread ?? 0).toLocaleString()}
			</span>
		),
	},
	fieldCount: {
		getValue: ({ item }) => item?.field_count ?? 0,
	},
	completion: {
		getValue: ({ item }) => item?.completion_rate_30d ?? null,
		render: ({ item }) => (
			<span>
				{null === (item?.completion_rate_30d ?? null)
					? '\u2014'
					: `${Math.round(item.completion_rate_30d * 100)}%`}
			</span>
		),
	},
};
