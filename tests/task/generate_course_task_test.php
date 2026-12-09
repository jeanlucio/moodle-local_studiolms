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
 * Tests for the background course generation task.
 *
 * @package    local_studiolms
 * @copyright  2026 Jean Lúcio <jeanlucio@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_studiolms\task;

use local_studiolms\local\ai_resolver;
use local_studiolms\local\preset_loader;

/**
 * Integration tests for the generation pipeline and its events.
 */
#[\PHPUnit\Framework\Attributes\CoversClass(generate_course_task::class)]
final class generate_course_task_test extends \advanced_testcase {
    #[\Override]
    protected function setUp(): void {
        parent::setUp();
        global $CFG;
        require_once($CFG->dirroot . '/course/lib.php');
        require_once($CFG->dirroot . '/course/modlib.php');
        $this->resetAfterTest();
        // Deterministic AI: every call yields a small content payload.
        ai_resolver::set_provider_for_testing(
            static fn(string $s, string $u): string => '{"content": "<p>Generated body</p>"}'
        );
    }

    #[\Override]
    protected function tearDown(): void {
        ai_resolver::set_provider_for_testing(null);
        preset_loader::set_directory_for_testing(null);
        parent::tearDown();
    }

    /**
     * Seeds a course plus its outline and progress records.
     *
     * @param int $userid The owner user id.
     * @param array $structure The outline structure (objectives, sections).
     * @return array [course, progressid].
     */
    private function seed(int $userid, array $structure): array {
        global $DB;

        $course = $this->getDataGenerator()->create_course();
        $now = time();
        $outlineid = $DB->insert_record('local_studiolms_outline', (object) [
            'userid'       => $userid,
            'status'       => 'reviewed',
            'courseid'     => $course->id,
            'briefingjson' => json_encode(['theme' => 'Programming', 'mode' => 'standard', 'bloom' => 'general']),
            'outlinejson'  => json_encode($structure),
            'timecreated'  => $now,
            'timemodified' => $now,
        ]);
        $progressid = $DB->insert_record('local_studiolms_progress', (object) [
            'outlineid'    => $outlineid,
            'userid'       => $userid,
            'step'         => 0,
            'total'        => 0,
            'status'       => 'queued',
            'courseid'     => $course->id,
            'timecreated'  => $now,
            'timemodified' => $now,
        ]);

        return [$course, $progressid];
    }

    /**
     * Runs the configured task synchronously.
     *
     * @param int $progressid The progress record id.
     * @param bool $wipe Whether to wipe the course first.
     * @return void
     */
    private function run_task(int $progressid, bool $wipe = false): void {
        $task = new generate_course_task();
        $task->set_custom_data(['progressid' => $progressid, 'wipe' => $wipe ? 1 : 0]);
        $task->execute();
    }

    /**
     * A successful run builds the content, writes the log and fires course_generated.
     *
     * @return void
     */
    public function test_successful_generation_logs_and_fires_event(): void {
        global $DB, $USER;
        $this->setAdminUser();

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => ['Understand loops'],
            'sections' => [
                ['title' => 'Basics', 'activities' => [
                    ['type' => 'label', 'title' => 'Intro'],
                    ['type' => 'forum', 'title' => 'Discuss'],
                ]],
            ],
        ]);

        $sink = $this->redirectEvents();
        $this->run_task($progressid);
        $events = $sink->get_events();
        $sink->close();

        $progress = $DB->get_record('local_studiolms_progress', ['id' => $progressid]);
        $this->assertSame('completed', $progress->status);

        $this->assertSame(1, $DB->count_records('local_studiolms_generation_log', ['courseid' => $course->id]));

        $modinfo = get_fast_modinfo($course);
        $this->assertCount(1, $modinfo->get_instances_of('label'));
        $this->assertCount(1, $modinfo->get_instances_of('forum'));

        $generated = array_filter(
            $events,
            static fn($e) => $e instanceof \local_studiolms\event\course_generated
        );
        $this->assertCount(1, $generated);
        $event = reset($generated);
        $this->assertSame($course->id, $event->courseid);
        $this->assertSame('standard', $event->other['mode']);
    }

    /**
     * A user without the capability fails the run, fires generation_failed and
     * creates nothing.
     *
     * @return void
     */
    public function test_missing_capability_fails_and_fires_event(): void {
        global $DB;
        $student = $this->getDataGenerator()->create_user();

        [$course, $progressid] = $this->seed((int) $student->id, [
            'objectives' => [],
            'sections' => [
                ['title' => 'Basics', 'activities' => [['type' => 'label', 'title' => 'Intro']]],
            ],
        ]);
        $this->getDataGenerator()->enrol_user($student->id, $course->id, 'student');
        $this->setUser($student);

        $sink = $this->redirectEvents();
        $this->run_task($progressid);
        $events = $sink->get_events();
        $sink->close();

        $progress = $DB->get_record('local_studiolms_progress', ['id' => $progressid]);
        $this->assertSame('failed', $progress->status);

        $modinfo = get_fast_modinfo($course);
        $this->assertCount(0, $modinfo->get_instances_of('label'));

        $failed = array_filter(
            $events,
            static fn($e) => $e instanceof \local_studiolms\event\generation_failed
        );
        $this->assertCount(1, $failed);
        $this->assertSame($course->id, reset($failed)->courseid);
    }

    /**
     * Regression test: a teacher whose role is denied an activity type through core capabilities cannot
     * have the task create it (the permission may be revoked after the web service queued the run).
     *
     * @return void
     */
    public function test_activity_type_without_addinstance_fails_and_creates_nothing(): void {
        global $DB;

        $teacher = $this->getDataGenerator()->create_user();
        [$course, $progressid] = $this->seed((int) $teacher->id, [
            'objectives' => [],
            'sections' => [
                ['title' => 'Basics', 'activities' => [
                    ['type' => 'label', 'title' => 'Intro'],
                    ['type' => 'forum', 'title' => 'Discuss'],
                ]],
            ],
        ]);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability(
            'mod/forum:addinstance',
            CAP_PREVENT,
            $roleid,
            \context_course::instance($course->id)->id,
            true
        );
        accesslib_clear_all_caches_for_unit_testing();
        $this->setUser($teacher);

        $this->run_task($progressid);

        $this->assertSame('failed', $DB->get_field('local_studiolms_progress', 'status', ['id' => $progressid]));
        $modinfo = get_fast_modinfo($course);
        $this->assertCount(0, $modinfo->get_instances_of('label'));
        $this->assertCount(0, $modinfo->get_instances_of('forum'));
    }

    /**
     * Wiping removes the existing activities but always keeps the course's news forum.
     *
     * @return void
     */
    public function test_wipe_removes_activities_but_keeps_the_news_forum(): void {
        global $CFG, $DB, $USER;
        require_once($CFG->dirroot . '/mod/forum/lib.php');
        $this->setAdminUser();

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Fresh', 'activities' => [['type' => 'label', 'title' => 'New']]]],
        ]);
        forum_get_course_forum($course->id, 'news');
        for ($i = 1; $i <= 3; $i++) {
            $this->getDataGenerator()->create_module('forum', ['course' => $course->id, 'section' => 1, 'type' => 'general']);
        }
        $this->getDataGenerator()->create_module('label', ['course' => $course->id, 'section' => 1]);

        $this->run_task($progressid, true);

        $this->assertSame('completed', $DB->get_field('local_studiolms_progress', 'status', ['id' => $progressid]));
        $this->assertSame(0, $DB->count_records('forum', ['course' => $course->id, 'type' => 'general']));
        $this->assertSame(1, $DB->count_records('forum', ['course' => $course->id, 'type' => 'news']));
        $this->assertCount(1, get_fast_modinfo($course)->get_instances_of('label'));
    }

    /**
     * Points the AI at a payload every builder accepts and the presets at an empty catalog.
     *
     * @return void
     */
    private function universal_ai(): void {
        $empty = make_request_directory();
        preset_loader::set_directory_for_testing($empty);
        ai_resolver::set_provider_for_testing(static fn(string $system, string $user): string => json_encode([
            'strategy'  => 'blocks',
            'blocks'    => [['type' => 'callout', 'html' => '<p>Universal block</p>']],
            'content'   => '<p>Universal body</p>',
            'intro'        => 'Universal intro',
            'question'     => 'Universal question?',
            'steps'        => [['title' => 'First step', 'description' => 'Do it']],
            'tip'          => 'Universal tip',
            'general'      => 'Universal general objective',
            'sections'     => ['Universal section sentence'],
            'deliverables' => ['A file'],
            'criteria'     => [['criterion' => 'Clarity', 'expectation' => 'Clear text']],
            'questions' => [['type' => 'truefalse', 'question' => 'PHP is a language.', 'answer' => true]],
            'terms'     => [['term' => 'Variable', 'definition' => 'A named storage.']],
        ]));
    }

    /**
     * Returns the progress record.
     *
     * @param int $progressid The progress id.
     * @return \stdClass
     */
    private function progress(int $progressid): \stdClass {
        global $DB;
        return $DB->get_record('local_studiolms_progress', ['id' => $progressid], '*', MUST_EXIST);
    }

    /**
     * Regression guard for the first page: the course gets a plan page in section 0 built from the outline,
     * once, before the first content page.
     *
     * @return void
     */
    public function test_first_page_also_creates_the_course_plan_page(): void {
        global $DB, $USER;
        $this->setAdminUser();
        $this->universal_ai();

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [
                ['type' => 'page', 'title' => 'Intro'],
                ['type' => 'page', 'title' => 'Second'],
            ]]],
        ]);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('completed', $progress->status);
        $plantitle = get_string('courseplantitle', 'local_studiolms');
        $this->assertSame(1, $DB->count_records('page', ['course' => $course->id, 'name' => $plantitle]));
        $this->assertSame(3, $DB->count_records('page', ['course' => $course->id]));
        $plancm = $DB->get_record_sql(
            "SELECT cm.id, cs.section
               FROM {course_modules} cm
               JOIN {modules} m ON m.id = cm.module AND m.name = 'page'
               JOIN {page} p ON p.id = cm.instance
               JOIN {course_sections} cs ON cs.id = cm.section
              WHERE cm.course = :courseid AND p.name = :name",
            ['courseid' => $course->id, 'name' => $plantitle]
        );
        $this->assertEquals(0, $plancm->section);
        $report = json_decode($progress->reportjson, true);
        $this->assertSame('plan', $report[0]['preset']);
        $this->assertSame($plantitle, $report[0]['title']);
        $this->assertCount(3, $report);
        $this->assertSame(4, (int) $progress->total);
        $this->assertSame((int) $progress->total, (int) $progress->step);
    }


    /**
     * Every activity type is built in its section, with a report entry each and no warnings when the AI works.
     *
     * @return void
     */
    public function test_every_activity_type_is_built_and_reported(): void {
        global $DB, $USER;
        $this->setAdminUser();
        $this->universal_ai();
        $types = ['page', 'label', 'forum', 'assign', 'glossary', 'quiz'];

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => ['Learn'],
            'sections' => [['title' => 'All', 'activities' => array_map(
                static fn(string $type): array => ['type' => $type, 'title' => 'Item ' . $type],
                $types
            )]],
        ]);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('completed', $progress->status);
        $this->assertSame([], json_decode($progress->warnings, true));
        $modinfo = get_fast_modinfo($course);
        foreach ($types as $type) {
            $this->assertCount($type === 'page' ? 2 : 1, $modinfo->get_instances_of($type), $type);
        }
        $report = json_decode($progress->reportjson, true);
        $this->assertSame($types, array_slice(array_column($report, 'type'), 1));
        $this->assertNotContains(true, array_column($report, 'degraded'));
        $glossary = $DB->get_record('glossary', ['course' => $course->id], '*', MUST_EXIST);
        $this->assertCount(1, \local_studiolms\local\glossary_builder::get_terms((int) $glossary->id));
    }

    /**
     * When the AI gives nothing usable the course is still built, and each simplified activity is a warning.
     *
     * @return void
     */
    public function test_degraded_activities_are_recorded_as_warnings(): void {
        global $USER;
        $this->setAdminUser();
        preset_loader::set_directory_for_testing(make_request_directory());
        ai_resolver::set_provider_for_testing(static fn(string $system, string $user): string => 'not json');

        [, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [
                ['type' => 'forum', 'title' => 'Discuss'],
                ['type' => 'assign', 'title' => 'Essay'],
                ['type' => 'glossary', 'title' => 'Terms'],
                ['type' => 'quiz', 'title' => 'Check'],
                ['type' => 'video', 'title' => 'Clip'],
            ]]],
        ]);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('completed', $progress->status);
        $warnings = implode('|', json_decode($progress->warnings, true));
        foreach (['Discuss', 'Essay', 'Terms', 'Check', 'Clip'] as $title) {
            $this->assertStringContainsString($title, $warnings);
        }
        $this->assertContains('page', array_column(json_decode($progress->reportjson, true), 'type'));
        $this->assertNotContains('video', array_column(json_decode($progress->reportjson, true), 'type'));
        $this->assertNotContains(false, array_column(json_decode($progress->reportjson, true), 'degraded'));
    }

    /**
     * A failure part-way through removes everything the run created, marks it failed and fires the event.
     *
     * The second section holds a malformed activity, which fails after the first section was fully built. The
     * first page also creates the plan page in section 0, which only the per-module cleanup can remove.
     *
     * @return void
     */
    public function test_failure_rolls_back_everything_created(): void {
        global $DB, $USER;
        $this->setAdminUser();
        $this->universal_ai();

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [
                ['title' => 'Built first', 'activities' => [
                    ['type' => 'page', 'title' => 'Intro'],
                    ['type' => 'label', 'title' => 'Divider'],
                ]],
                ['title' => 'Broken', 'activities' => ['not an activity']],
            ],
        ]);
        $sectionsbefore = $DB->count_records('course_sections', ['course' => $course->id]);

        $sink = $this->redirectEvents();
        $this->run_task($progressid);
        $events = $sink->get_events();
        $sink->close();

        $progress = $this->progress($progressid);
        $this->assertSame('failed', $progress->status);
        $this->assertNotSame('', (string) $progress->errormsg);
        $this->assertSame(0, $DB->count_records('course_modules', ['course' => $course->id]));
        $this->assertSame($sectionsbefore, $DB->count_records('course_sections', ['course' => $course->id]));
        $failed = array_filter($events, static fn($e) => $e instanceof \local_studiolms\event\generation_failed);
        $this->assertCount(1, $failed);
        $this->assertSame(0, $DB->count_records('local_studiolms_generation_log', ['courseid' => $course->id]));
    }

    /**
     * Regression test: a long section or activity title used to overflow the varchar(255) progress message,
     * which made every progress update fail, including the one recording the failure, so the run crashed and
     * stayed "running" forever.
     *
     * @return void
     */
    public function test_long_titles_do_not_break_progress_tracking(): void {
        global $USER;
        $this->setAdminUser();
        $this->universal_ai();
        $long = str_repeat('é', 400);

        [, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => $long, 'activities' => [['type' => 'label', 'title' => $long]]]],
        ]);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('completed', $progress->status);
        $this->assertLessThanOrEqual(255, \core_text::strlen($progress->message));
    }

    /**
     * Even the failure path survives a long title: the run is marked failed instead of crashing.
     *
     * @return void
     */
    public function test_failure_with_a_long_message_is_still_recorded(): void {
        global $USER;
        $this->setAdminUser();
        $this->universal_ai();
        $long = str_repeat('x', 400);

        [, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => $long, 'activities' => ['not an activity']]],
        ]);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('failed', $progress->status);
        $this->assertLessThanOrEqual(255, \core_text::strlen($progress->message));
    }

    /**
     * The task has a name for the list of adhoc tasks.
     *
     * @return void
     */
    public function test_the_task_has_a_name(): void {
        $this->assertSame(
            get_string('task_generate_course', 'local_studiolms'),
            (new generate_course_task())->get_name()
        );
    }

    /**
     * A progress record that is gone ends the task quietly: there is nothing to run.
     *
     * @return void
     */
    public function test_a_missing_progress_record_ends_the_task_quietly(): void {
        $this->setAdminUser();

        $this->run_task(987654);

        $this->assertDebuggingNotCalled();
    }

    /**
     * A type the plugin does not know is built as a page.
     *
     * @return void
     */
    public function test_an_unknown_activity_type_is_built_as_a_page(): void {
        global $USER;
        $this->setAdminUser();
        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'poem', 'title' => 'A verse']]]],
        ]);

        $this->run_task($progressid);

        $this->assertSame('completed', $this->progress($progressid)->status);
        $names = array_map(fn($cm) => $cm->name, get_fast_modinfo($course)->get_instances_of('page'));
        $this->assertContains('A verse', $names);
    }

    /**
     * A gamified course gets the PlayerHUD setup after its content, where that plugin is installed.
     *
     * @return void
     */
    public function test_a_gamified_course_gets_the_playerhud_setup(): void {
        global $DB, $USER;
        if (!\local_studiolms\local\gamification_setup::is_available()) {
            $this->markTestSkipped('block_playerhud is not installed in this environment.');
        }
        $this->setAdminUser();
        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'forum', 'title' => 'Talk']]]],
        ]);
        $outline = $DB->get_record('local_studiolms_progress', ['id' => $progressid]);
        $DB->set_field('local_studiolms_outline', 'briefingjson', json_encode([
            'theme' => 'Programming', 'mode' => 'gamified', 'bloom' => 'general', 'profile' => 'narrative',
        ]), ['id' => $outline->outlineid]);

        $this->run_task($progressid);

        $this->assertSame('completed', $this->progress($progressid)->status);
        $this->assertTrue($DB->record_exists('block_instances', [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($course->id)->id,
        ]));
    }

    /**
     * A teacher who may not add the block is not given it: the course is built and the report says it was left out.
     *
     * @return void
     */
    public function test_the_playerhud_block_is_not_added_for_a_teacher_who_may_not_add_it(): void {
        global $DB;
        if (!\local_studiolms\local\gamification_setup::is_available()) {
            $this->markTestSkipped('block_playerhud is not installed in this environment.');
        }
        $teacher = $this->getDataGenerator()->create_user();
        [$course, $progressid] = $this->seed((int) $teacher->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'forum', 'title' => 'Talk']]]],
        ]);
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $roleid = $DB->get_field('role', 'id', ['shortname' => 'editingteacher'], MUST_EXIST);
        assign_capability('block/playerhud:addinstance', CAP_PREVENT, $roleid, \context_course::instance($course->id)->id, true);
        accesslib_clear_all_caches_for_unit_testing();
        $outline = $DB->get_record('local_studiolms_progress', ['id' => $progressid]);
        $DB->set_field('local_studiolms_outline', 'briefingjson', json_encode([
            'theme' => 'Programming', 'mode' => 'gamified', 'bloom' => 'general', 'profile' => 'narrative',
        ]), ['id' => $outline->outlineid]);

        $this->setUser($teacher);
        $this->run_task($progressid);

        $progress = $this->progress($progressid);
        $this->assertSame('completed', $progress->status, (string) $progress->errormsg);
        $this->assertFalse($DB->record_exists('block_instances', [
            'blockname' => 'playerhud',
            'parentcontextid' => \context_course::instance($course->id)->id,
        ]));
        $this->assertStringContainsString(
            get_string('error_playerhud_permission', 'local_studiolms'),
            implode('|', json_decode($progress->warnings, true))
        );
    }

    /**
     * When the AI fails while the questions of a quiz are made, the course still completes, and the quiz is
     * reported as degraded.
     *
     * @return void
     */
    public function test_a_quiz_whose_questions_fail_is_degraded_and_the_run_completes(): void {
        global $USER;
        $this->setAdminUser();
        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'quiz', 'title' => 'Check']]]],
        ]);
        ai_resolver::set_provider_for_testing(static function (): string {
            throw new \RuntimeException('No provider.');
        });

        $this->run_task($progressid);

        $this->assertSame('completed', $this->progress($progressid)->status);
        $this->assertCount(1, get_fast_modinfo($course)->get_instances_of('quiz'));
        $this->assertDebuggingCalled();
    }

    /**
     * An outline with no section fails before anything is wiped: the course keeps what it had and the run does not
     * end as done.
     *
     * @return void
     */
    public function test_an_outline_with_no_section_fails_before_wiping_the_course(): void {
        global $USER;
        $this->setAdminUser();
        [$course, $progressid] = $this->seed((int) $USER->id, ['objectives' => [], 'sections' => []]);
        $label = $this->getDataGenerator()->create_module('label', ['course' => $course->id]);

        $this->run_task($progressid, true);

        $this->assertSame('failed', $this->progress($progressid)->status);
        $this->assertArrayHasKey($label->cmid, get_fast_modinfo($course)->get_cms(), 'nothing was wiped');
    }

    /**
     * The name of the course in the plan page, in the warning and in the prompt is the name the course page shows:
     * with the multilang filter on, the one in the language of the user and not the spans of the stored value.
     *
     * @return void
     */
    public function test_the_course_name_reaches_the_plan_page_and_the_prompt_as_plain_text(): void {
        global $DB, $USER;
        $this->setAdminUser();
        filter_set_global_state('multilang', TEXTFILTER_ON);
        set_config('stringfilters', 'multilang');
        set_config('filterall', 1);

        [$course, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => ['Understand loops'],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'page', 'title' => 'Intro']]]],
        ]);
        $DB->set_field('course', 'fullname', '<span lang="en" class="multilang">Biology</span>'
            . '<span lang="pt_br" class="multilang">Biologia</span>', ['id' => $course->id]);
        $prompts = [];
        ai_resolver::set_provider_for_testing(static function (string $s, string $u) use (&$prompts): string {
            $prompts[] = $u;
            return '{"content": "<p>Generated body</p>"}';
        });

        $this->run_task($progressid);

        $plan = $DB->get_record_select('page', 'course = :c AND name = :n', [
            'c' => $course->id, 'n' => get_string('courseplantitle', 'local_studiolms'),
        ], '*', MUST_EXIST);
        $this->assertStringContainsString('Biology', $plan->content);
        $this->assertStringNotContainsString('multilang', $plan->content);
        $this->assertStringNotContainsString('Biologia', $plan->content);
        $titles = array_filter($prompts, static fn(string $u): bool => str_contains($u, 'Course title:'));
        $this->assertNotEmpty($titles);
        foreach ($titles as $prompt) {
            $this->assertStringContainsString('Course title: Biology', $prompt);
        }
    }

    /**
     * Once the course is built, the pasted reference material is no longer kept in the draft; the rest of the
     * briefing stays.
     *
     * @return void
     */
    public function test_a_completed_run_drops_the_pasted_reference(): void {
        global $DB, $USER;
        $this->setAdminUser();

        [, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Basics', 'activities' => [['type' => 'label', 'title' => 'Intro']]]],
        ]);
        $outlineid = $this->progress($progressid)->outlineid;
        $DB->set_field('local_studiolms_outline', 'briefingjson', json_encode([
            'theme' => 'Programming', 'reference' => 'Class list: Ana, Bruno', 'mode' => 'standard', 'bloom' => 'general',
        ]), ['id' => $outlineid]);

        $this->run_task($progressid);

        $this->assertSame('completed', $this->progress($progressid)->status);
        $briefing = json_decode($DB->get_field('local_studiolms_outline', 'briefingjson', ['id' => $outlineid]), true);
        $this->assertArrayNotHasKey('reference', $briefing);
        $this->assertSame('Programming', $briefing['theme']);
    }

    /**
     * A failed run keeps the reference, since the teacher can start the generation again from the same outline.
     *
     * @return void
     */
    public function test_a_failed_run_keeps_the_pasted_reference(): void {
        global $DB, $USER;
        $this->setAdminUser();
        $this->universal_ai();

        [, $progressid] = $this->seed((int) $USER->id, [
            'objectives' => [],
            'sections' => [['title' => 'Broken', 'activities' => ['not an activity']]],
        ]);
        $outlineid = $this->progress($progressid)->outlineid;
        $DB->set_field('local_studiolms_outline', 'briefingjson', json_encode([
            'theme' => 'Programming', 'reference' => 'Syllabus notes', 'mode' => 'standard', 'bloom' => 'general',
        ]), ['id' => $outlineid]);

        $this->run_task($progressid);

        $this->assertSame('failed', $this->progress($progressid)->status);
        $briefing = json_decode($DB->get_field('local_studiolms_outline', 'briefingjson', ['id' => $outlineid]), true);
        $this->assertSame('Syllabus notes', $briefing['reference']);
    }
}
