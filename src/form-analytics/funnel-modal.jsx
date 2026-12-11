/**
 * WordPress Dependencies
 */
import {
	Modal,
	Notice,
	Spinner,
	__experimentalToggleGroupControl as ToggleGroupControl,
	__experimentalToggleGroupControlOption as ToggleGroupControlOption,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';

/**
 * Internal Dependencies
 */
import { RANGES, buildFunnelRows, formatPercent } from './funnel';
import useReport from './use-report';

function RankedTable({ title, caption, rows, labelOf, labelHeading }) {
	return (
		<section className="prc-form-analytics__table">
			<h3>{title}</h3>
			<p className="prc-form-analytics__caption">{caption}</p>
			{rows.length ? (
				<table>
					<thead>
						<tr>
							<th>{labelHeading}</th>
							<th>{__('Count', 'prc-block-forms')}</th>
						</tr>
					</thead>
					<tbody>
						{rows.map((row) => (
							<tr key={labelOf(row)}>
								<td>{labelOf(row)}</td>
								<td>{row.count}</td>
							</tr>
						))}
					</tbody>
				</table>
			) : (
				<p>
					{__('Nothing recorded in this period.', 'prc-block-forms')}
				</p>
			)}
		</section>
	);
}

export default function FunnelModal({ formId, onClose }) {
	const [days, setDays] = useState(30);
	const { report, isLoading, error } = useReport(formId, days);
	const rows = report ? buildFunnelRows(report) : [];

	return (
		<Modal
			title={__('Form funnel', 'prc-block-forms')}
			onRequestClose={onClose}
			className="prc-form-analytics__modal"
		>
			<ToggleGroupControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				isBlock
				label={__('Period', 'prc-block-forms')}
				value={String(days)}
				onChange={(value) => setDays(Number(value))}
			>
				{RANGES.map((range) => (
					<ToggleGroupControlOption
						key={range}
						value={String(range)}
						label={sprintf(
							/* translators: %d: number of days. */
							_n('%d day', '%d days', range, 'prc-block-forms'),
							range
						)}
					/>
				))}
			</ToggleGroupControl>

			{isLoading && <Spinner />}
			{error && (
				<Notice status="error" isDismissible={false}>
					{error}
				</Notice>
			)}

			{report && (
				<>
					<ol className="prc-form-analytics__funnel">
						{rows.map((row) => (
							<li key={row.key}>
								<span className="prc-form-analytics__funnel-label">
									{row.label}
								</span>
								<span className="prc-form-analytics__funnel-bar">
									<span
										style={{
											width: `${Math.round(row.share * 100)}%`,
										}}
									/>
								</span>
								<span className="prc-form-analytics__funnel-count">
									{row.count}
								</span>
							</li>
						))}
					</ol>
					<p className="prc-form-analytics__rates">
						{sprintf(
							/* translators: 1: start rate, 2: completion rate, 3: abandon rate. */
							__(
								'Start rate %1$s. Completion rate %2$s. Abandon rate %3$s.',
								'prc-block-forms'
							),
							formatPercent(report.rates.start_rate),
							formatPercent(report.rates.completion_rate),
							formatPercent(report.rates.abandon_rate)
						)}
					</p>
					<div className="prc-form-analytics__tables">
						<RankedTable
							title={__('Where readers leave', 'prc-block-forms')}
							caption={__(
								'The last field a reader used before they left the form.',
								'prc-block-forms'
							)}
							rows={report.abandon_fields}
							labelOf={(row) => row.field_name}
							labelHeading={__('Field', 'prc-block-forms')}
						/>
						<RankedTable
							title={__(
								'Fields that block readers',
								'prc-block-forms'
							)}
							caption={__(
								'Required fields that were empty when a reader tried to continue.',
								'prc-block-forms'
							)}
							rows={report.validation_fields}
							labelOf={(row) => row.field_name}
							labelHeading={__('Field', 'prc-block-forms')}
						/>
						<RankedTable
							title={__(
								'Pages where readers leave',
								'prc-block-forms'
							)}
							caption={__(
								'The page a reader was on when they left.',
								'prc-block-forms'
							)}
							rows={report.abandon_pages}
							labelOf={(row) =>
								sprintf(
									/* translators: %d: page number of the form. */
									__('Page %d', 'prc-block-forms'),
									row.page_index + 1
								)
							}
							labelHeading={__('Page', 'prc-block-forms')}
						/>
					</div>
				</>
			)}
		</Modal>
	);
}
