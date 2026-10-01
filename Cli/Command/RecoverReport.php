<?php

namespace USIPS\NCMEC\Cli\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Formatter\OutputFormatter;

class RecoverReport extends Command
{
    protected function configure()
    {
        $this->setName('usips-ncmec:recover-report')
            ->setDescription('Review missing legacy sources, reconcile a finished file list, or replace a confirmed expired attempt.')
            ->addArgument('case-id', InputArgument::REQUIRED, 'Exact local case ID')
            ->addArgument('report-id', InputArgument::REQUIRED, 'Exact local report ID')
            ->addOption('remote-id', null, InputOption::VALUE_REQUIRED, 'Exact NCMEC report ID')
            ->addOption('action', null, InputOption::VALUE_REQUIRED, 'missing-review, verify-files or replace-expired')
            ->addOption('operator', null, InputOption::VALUE_REQUIRED, 'Existing administrator user ID with the NCMEC permission')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason for this operator decision')
            ->addOption('api-log-id', null, InputOption::VALUE_REQUIRED, 'Archived successful finish or report-does-not-exist API log ID')
            ->addOption('review-file', null, InputOption::VALUE_REQUIRED, 'JSON receipt with exact case/report/remote identity and external review reference')
            ->addOption('execute', null, InputOption::VALUE_NONE, 'Persist the reviewed local recovery action; default is read-only analysis');
    }

    protected function execute(InputInterface $input, OutputInterface $output)
    {
        try
        {
            $caseId = $this->positiveId($input->getArgument('case-id'), 'case-id');
            $reportId = $this->positiveId($input->getArgument('report-id'), 'report-id');
            $remoteId = $this->positiveId($input->getOption('remote-id'), 'remote-id');
            $operatorId = $this->positiveId($input->getOption('operator'), 'operator');
            $apiLogId = $input->getOption('api-log-id') === null ? null
                : $this->positiveId($input->getOption('api-log-id'), 'api-log-id');
            $review = null;
            $reviewPath = $input->getOption('review-file');
            if ($reviewPath !== null)
            {
                if (!is_file($reviewPath) || !is_readable($reviewPath) || filesize($reviewPath) > 1048576)
                {
                    throw new \RuntimeException('The review file must be a readable JSON file smaller than 1 MiB.');
                }
                $review = json_decode(file_get_contents($reviewPath), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($review))
                {
                    throw new \RuntimeException('The review file must contain one JSON object.');
                }
            }
            $result = \XF::app()->service('USIPS\NCMEC:Report\Recovery')->review($caseId, $reportId, $remoteId,
                (string)$input->getOption('action'), $operatorId, (string)$input->getOption('reason'),
                $apiLogId, $review, (bool)$input->getOption('execute'));
            $output->writeln(sprintf('%s: case #%d, local report #%d, NCMEC report %d; %s.',
                $result['executed'] ? 'Recorded recovery' : 'Dry run', $caseId, $reportId, $remoteId, $result['action']));
            $data = $result['review_data'];
            if ($result['action'] === 'missing-review')
            {
                $output->writeln(sprintf('%d missing content association(s), %d missing attachment association(s) reviewed as unavailable.',
                    count($data['missing_content']), count($data['missing_attachments'])));
                $output->writeln('This records local missing-at-review metadata. It does not claim that the absent source was exported.');
                foreach ($data['missing_content'] as $missing)
                {
                    $association = $missing['association'];
                    $output->writeln(sprintf('  Missing content: incident #%d, %s #%d.',
                        $association['incident_id'], OutputFormatter::escape($association['content_type']), $association['content_id']));
                }
                foreach ($data['missing_attachments'] as $missing)
                {
                    $association = $missing['association'];
                    $output->writeln(sprintf('  Missing attachment: incident #%d, data_id %d.',
                        $association['incident_id'], $association['data_id']));
                }
            }
            elseif ($result['action'] === 'verify-files')
            {
                $output->writeln(sprintf('%d confirmed local file ID(s); %d additional remote file ID(s) recorded as orphan uploads.',
                    count($data['local_file_ids']), count($data['orphan_file_ids'])));
                $output->writeln('  Confirmed local receipt file IDs: ' . OutputFormatter::escape(implode(', ', $data['local_file_ids'])));
                $output->writeln('  Additional remote orphan file IDs: ' . OutputFormatter::escape(implode(', ', $data['orphan_file_ids'])));
            }
            else
            {
                $output->writeln('The expired attempt, API history, receipts and export archive are retained.');
                if (!empty($result['replacement_report_id']))
                {
                    $output->writeln('Replacement local report #' . $result['replacement_report_id'] . ' is ready to resume.');
                }
                if (!empty($data['job_reset']))
                {
                    $output->writeln('Stopped finalize job #' . $data['job_reset']['job_id'] . ' will restart from its initial case state.');
                }
            }
            if ($result['executed'])
            {
                $output->writeln('Audit decision #' . $result['recovery_id'] . '.');
                $output->writeln(sprintf('Resume after review: php cmd.php usips-ncmec:resume-case %d%s --execute',
                    $caseId, !empty($result['cleanup_only']) ? ' --cleanup-only' : ''));
            }
            else
            {
                $output->writeln('Read-only analysis. Add --execute to persist this exact reviewed action.');
            }
            return 0;
        }
        catch (\Throwable $e)
        {
            $output->writeln('<error>' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . '</error>');
            return 1;
        }
    }

    private function positiveId($value, string $name): int
    {
        if (!is_scalar($value) || !preg_match('/^[1-9][0-9]*$/D', (string)$value)
            || strlen((string)$value) > 10 || (float)$value > 4294967295)
        {
            throw new \InvalidArgumentException('--' . $name . ' must be an exact positive numeric ID.');
        }
        return (int)$value;
    }
}
