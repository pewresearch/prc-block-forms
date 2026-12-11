/**
 * WordPress Dependencies
 */
import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { Button, Notice, Spinner } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * Internal Dependencies
 */
import FunnelModal from './funnel-modal';
import { formatPercent } from './funnel';
import useReport from './use-report';
import './style.scss';

const SUMMARY_DAYS = 30;

export default function AnalyticsPanel({ formId }) {
	const [open, setOpen] = useState(false);
	const { report, isLoading, error } = useReport(formId, SUMMARY_DAYS);
	const totals = report?.totals;

	return (
		<>
			<PluginDocumentSettingPanel
				name="prc-form-analytics"
				title={__('Analytics', 'prc-block-forms')}
			>
				<p className="prc-form-analytics__period">
					{__('Last 30 days', 'prc-block-forms')}
				</p>
				{isLoading && <Spinner />}
				{error && (
					<Notice status="error" isDismissible={false}>
						{error}
					</Notice>
				)}
				{totals && (
					<dl className="prc-form-analytics__summary">
						<div>
							<dt>{__('Views', 'prc-block-forms')}</dt>
							<dd>{totals.view}</dd>
						</div>
						<div>
							<dt>{__('Started', 'prc-block-forms')}</dt>
							<dd>{totals.start}</dd>
						</div>
						<div>
							<dt>{__('Submissions', 'prc-block-forms')}</dt>
							<dd>{totals.success}</dd>
						</div>
						<div>
							<dt>{__('Completion', 'prc-block-forms')}</dt>
							<dd>
								{formatPercent(report.rates.completion_rate)}
							</dd>
						</div>
						<div>
							<dt>{__('Start rate', 'prc-block-forms')}</dt>
							<dd>{formatPercent(report.rates.start_rate)}</dd>
						</div>
					</dl>
				)}
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={() => setOpen(true)}
				>
					{__('View funnel', 'prc-block-forms')}
				</Button>
			</PluginDocumentSettingPanel>
			{open && (
				<FunnelModal formId={formId} onClose={() => setOpen(false)} />
			)}
		</>
	);
}
