<?php

namespace SimpleJWTLogin\Cli;

use SimpleJWTLogin\Modules\Abilities\AuditLog\AnalyzeAuditLogAbility;
use SimpleJWTLogin\Modules\Abilities\AuditLog\GetAuditLogAbility;
use SimpleJWTLogin\Repositories\AuditLog\AuditLogRepository;

/**
 * Read the activity (audit) log.
 */
class LogCommand extends AbstractCommand
{
    /**
     * List activity log entries, newest first.
     *
     * ## OPTIONS
     *
     * [--event-type=<event>]
     * : For example auth.login.failed.
     *
     * [--status=<status>]
     * : success or failure.
     * ---
     * options:
     *   - success
     *   - failure
     * ---
     *
     * [--user-id=<id>]
     * : Entries of one user.
     *
     * [--page=<page>]
     * : Page number. Default: 1.
     *
     * [--per-page=<count>]
     * : Entries per page, up to 100. Default: 20.
     *
     * [--all]
     * : Every matching entry, for example to export the log. Ignores --page and --per-page.
     *
     * [--fields=<fields>]
     * : Comma separated fields to show.
     *
     * [--format=<format>]
     * : table, csv, json, yaml or count. Default: table.
     *
     * ## EXAMPLES
     *
     *     wp jwt log list --status=failure --per-page=50
     *     wp jwt log list --all --format=csv > audit-log.csv
     *     wp jwt log list --event-type=cli.command.success --format=json
     *
     * @subcommand list
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function listEntries(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        $input = array();
        foreach (array('event-type', 'status', 'user-id', 'page', 'per-page') as $option) {
            if (isset($assocArgs[$option])) {
                $input[str_replace('-', '_', $option)] = $assocArgs[$option];
            }
        }

        $ability = new GetAuditLogAbility($this->createSettings(), $this->createAuditLogRepository());
        $items = isset($assocArgs['all'])
            ? $this->allEntries($ability, $input)
            : $this->runAbility($ability, $input)['items'];
        $this->outputItems(
            $items,
            $assocArgs,
            array('id', 'created_at', 'event_type', 'status', 'user_id', 'ip_address', 'message')
        );
    }

    /**
     * Every page of entries.
     *
     * @param GetAuditLogAbility $ability
     * @param array              $input
     * @return array
     */
    protected function allEntries(GetAuditLogAbility $ability, array $input)
    {
        $input['per_page'] = GetAuditLogAbility::MAX_PER_PAGE;
        $items = array();
        $page = 1;
        do {
            $input['page'] = $page++;
            $batch = $this->runAbility($ability, $input)['items'];
            $items = array_merge($items, $batch);
            $isFullPage = count($batch) === GetAuditLogAbility::MAX_PER_PAGE;
        } while ($isFullPage);

        return $items;
    }

    /**
     * Summarize the activity log: failure rates, top failing IPs, users and API keys, and findings.
     *
     * ## OPTIONS
     *
     * [--hours=<hours>]
     * : Time window in hours. Default: 24.
     *
     * [--format=<format>]
     * : Output format. Accepts 'text' or 'json'. Default: 'text'.
     *
     * ## EXAMPLES
     *
     *     wp jwt log analyze --hours=168
     *
     * @param array $args
     * @param array $assocArgs
     * @return void
     */
    public function analyze(array $args, array $assocArgs)
    {
        $this->rejectPositionalArgs($args);
        $format = $this->getFormat($assocArgs);
        $input = isset($assocArgs['hours']) ? array('hours' => (int) $assocArgs['hours']) : array();
        $report = $this->runAbility(new AnalyzeAuditLogAbility($this->createSettings(), $this->createAuditLogRepository()), $input);
        if ($format === self::FORMAT_JSON) {
            \WP_CLI::line((string) json_encode($report));
            return;
        }

        $this->outputKeyValue(array_merge($report['window'], $report['totals']), $format);
        foreach (array('by_event', 'top_failing_ips', 'top_failing_users', 'findings') as $section) {
            if (empty($report[$section])) {
                continue;
            }
            \WP_CLI::line('');
            \WP_CLI::line($section);
            $this->outputItems($report[$section], array(), array_keys($report[$section][0]));
        }
    }

    /**
     * @return AuditLogRepository
     */
    protected function createAuditLogRepository()
    {
        global $wpdb;

        return new AuditLogRepository($wpdb);
    }
}
