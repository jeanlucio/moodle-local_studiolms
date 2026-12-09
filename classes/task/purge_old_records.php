<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * Scheduled task that deletes old generation records.
 *
 * @package    local_studiolms
 * @copyright  2026 Jean Lúcio <jeanlucio@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_studiolms\task;

/**
 * Deletes the wizard drafts, progress records and generation log entries older than the retention period.
 *
 * These rows only matter while a generation runs (the draft feeds the background task, the progress record is
 * what step 3 polls) and as history afterwards; nothing reads them once the course is built, so deleting old ones
 * changes no behaviour. A draft keeps the theme and, until the course is built, the reference material the teacher
 * pasted, which is why it does not stay for as long as the course exists.
 *
 * @package    local_studiolms
 * @copyright  2026 Jean Lúcio <jeanlucio@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class purge_old_records extends \core\task\scheduled_task {
    /** @var int Days kept when the site has no value for the setting yet, its default. */
    private const DEFAULT_DAYS = 365;

    /**
     * Returns the task name shown in the scheduled tasks admin page.
     *
     * @return string
     */
    public function get_name(): string {
        return get_string('task_purge_old_records', 'local_studiolms');
    }

    /**
     * Deletes the rows older than the retention period; 0 keeps them forever.
     *
     * @return void
     */
    public function execute(): void {
        global $DB;

        $setting = get_config('local_studiolms', 'retentiondays');
        $days = $setting === false ? self::DEFAULT_DAYS : (int) $setting;
        if ($days <= 0) {
            return;
        }

        $params = ['cutoff' => time() - ($days * DAYSECS)];
        $DB->delete_records_select('local_studiolms_progress', 'timemodified < :cutoff', $params);
        $DB->delete_records_select('local_studiolms_outline', 'timemodified < :cutoff', $params);
        $DB->delete_records_select('local_studiolms_generation_log', 'timecreated < :cutoff', $params);
    }
}
