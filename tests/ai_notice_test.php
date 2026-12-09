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
 * Tests for the AI notice in the generation forms.
 *
 * @package    local_studiolms
 * @copyright  2026 Jean Lúcio <jeanlucio@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_studiolms;

/**
 * Checks that every form whose text goes to the AI tells the teacher so, next to the fields.
 *
 * @coversNothing
 */
final class ai_notice_test extends \advanced_testcase {
    /**
     * Each generation form shows the notice and ties the theme and reference fields to it.
     *
     * @return void
     */
    public function test_every_generation_form_shows_the_ai_notice(): void {
        global $OUTPUT;

        $sections = [['num' => 0, 'name' => 'General'], ['num' => 1, 'name' => 'Section 1']];
        $forms = [
            'wizard_step1' => [['courseid' => 5, 'sesskey' => 'abc', 'steplabel' => 'Step 1 of 3'], 'studiolms'],
            'wizard_section' => [['courseid' => 5, 'sections' => $sections], 'section'],
            'wizard_activity' => [
                ['courseid' => 5, 'sections' => $sections, 'activitytypes' => [['value' => 'page', 'label' => 'Page']]],
                'activity',
            ],
        ];
        $notice = s(get_string('ai_privacy_notice', 'local_studiolms'));

        foreach ($forms as $template => [$context, $prefix]) {
            $html = $OUTPUT->render_from_template('local_studiolms/' . $template, $context);
            $noticeid = $prefix . '-ai-notice';

            $this->assertStringContainsString($notice, $html, $template);
            $this->assertMatchesRegularExpression('/id="' . $noticeid . '"[^>]*>\s*' . preg_quote($notice, '/') . '/', $html);
            foreach (['theme', 'reference'] as $field) {
                $this->assertMatchesRegularExpression(
                    '/id="' . $prefix . '-' . $field . '"[^>]*aria-describedby="' . $noticeid . '"/s',
                    $html,
                    $template . ' ' . $field
                );
            }
        }
    }
}
