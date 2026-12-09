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
 * Tests for the scheduled task that deletes old generation records.
 *
 * @package    local_studiolms
 * @copyright  2026 Jean Lúcio <jeanlucio@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_studiolms\task;

/**
 * Unit tests for the retention of the wizard drafts, the progress records and the generation log.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(purge_old_records::class)]
final class purge_old_records_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
    }

    /**
     * Inserts one record per StudioLMS table, last touched the given number of days ago.
     *
     * @param int $courseid The course the records belong to.
     * @param int $daysago How many days ago the records were last written.
     * @return array Record ids keyed by table name.
     */
    private function seed(int $courseid, int $daysago): array {
        global $DB;

        $time = time() - ($daysago * DAYSECS);
        $userid = (int) $this->getDataGenerator()->create_user()->id;
        $outlineid = $DB->insert_record('local_studiolms_outline', (object) [
            'userid' => $userid,
            'status' => 'completed',
            'courseid' => $courseid,
            'briefingjson' => json_encode(['theme' => 'Algebra', 'reference' => 'Pasted notes']),
            'outlinejson' => '{}',
            'timecreated' => $time,
            'timemodified' => $time,
        ]);

        return [
            'local_studiolms_outline' => $outlineid,
            'local_studiolms_progress' => $DB->insert_record('local_studiolms_progress', (object) [
                'outlineid' => $outlineid,
                'userid' => $userid,
                'status' => 'completed',
                'courseid' => $courseid,
                'timecreated' => $time,
                'timemodified' => $time,
            ]),
            'local_studiolms_generation_log' => $DB->insert_record('local_studiolms_generation_log', (object) [
                'userid' => $userid,
                'courseid' => $courseid,
                'prompt' => 'Algebra',
                'outlinejson' => '{}',
                'timecreated' => $time,
                'timecompleted' => $time,
            ]),
        ];
    }

    /**
     * Asserts which of the seeded records still exist.
     *
     * @param array $ids Record ids keyed by table name, as seed() returns them.
     * @param bool $expected Whether they should still exist.
     * @return void
     */
    private function assert_kept(array $ids, bool $expected): void {
        global $DB;
        foreach ($ids as $table => $id) {
            $this->assertSame($expected, $DB->record_exists($table, ['id' => $id]), $table);
        }
    }

    /**
     * With the setting never saved, the records older than the default 365 days go and the newer ones stay.
     *
     * @return void
     */
    public function test_the_default_keeps_one_year(): void {
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $old = $this->seed($courseid, 366);
        $recent = $this->seed($courseid, 364);
        unset_config('retentiondays', 'local_studiolms');

        (new purge_old_records())->execute();

        $this->assert_kept($old, false);
        $this->assert_kept($recent, true);
    }

    /**
     * The configured number of days decides what goes.
     *
     * @return void
     */
    public function test_the_configured_period_is_used(): void {
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $old = $this->seed($courseid, 31);
        $recent = $this->seed($courseid, 29);
        set_config('retentiondays', 30, 'local_studiolms');

        (new purge_old_records())->execute();

        $this->assert_kept($old, false);
        $this->assert_kept($recent, true);
    }

    /**
     * 0 keeps every record, however old.
     *
     * @return void
     */
    public function test_zero_keeps_everything(): void {
        $courseid = (int) $this->getDataGenerator()->create_course()->id;
        $old = $this->seed($courseid, 4000);
        set_config('retentiondays', 0, 'local_studiolms');

        (new purge_old_records())->execute();

        $this->assert_kept($old, true);
    }

    /**
     * The task has a translated name and is registered to run on its own.
     *
     * @return void
     */
    public function test_the_task_is_registered_with_a_name(): void {
        $this->assertSame(
            get_string('task_purge_old_records', 'local_studiolms'),
            (new purge_old_records())->get_name()
        );
        $this->assertInstanceOf(
            purge_old_records::class,
            \core\task\manager::get_scheduled_task(purge_old_records::class)
        );
    }
}
