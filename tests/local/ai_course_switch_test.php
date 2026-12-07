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
 * Tests for the course's "Enable AI tools" switch in the AI routing layer.
 *
 * @package    mod_playervideo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playervideo\local;

use core_external\external_api;

/**
 * The switch holds for every AI source, the AI Hub included.
 *
 * @package    mod_playervideo
 * @covers     \mod_playervideo\local\ai_service
 * @covers     \mod_playervideo\external\generate_question_ai
 */
final class ai_course_switch_test extends \advanced_testcase {
    #[\Override]
    protected function tearDown(): void {
        if (class_exists(\local_aihub\ai::class)) {
            \local_aihub\ai::set_client_for_testing(null);
        }
        parent::tearDown();
    }

    /**
     * The switch of a course turns the AI tools off for its activities, and nowhere else.
     */
    public function test_enabled_in_context_follows_the_course_switch(): void {
        $this->resetAfterTest();

        $off = $this->getDataGenerator()->create_course();
        $on = $this->getDataGenerator()->create_course();
        $offcm = $this->getDataGenerator()->create_module('playervideo', ['course' => $off->id]);
        $oncm = $this->getDataGenerator()->create_module('playervideo', ['course' => $on->id]);
        $this->assertTrue(ai_service::enabled_in_context(\context_module::instance($offcm->cmid)));

        $this->turn_ai_off($off);
        $this->assertFalse(ai_service::enabled_in_context(\context_module::instance($offcm->cmid)));
        $this->assertTrue(ai_service::enabled_in_context(\context_module::instance($oncm->cmid)));
    }

    /**
     * An activity in a course with the AI tools turned off has no AI source and sends nothing to
     * the AI Hub, even with a hub key.
     *
     * Regression test: the switch was only checked on the core_ai path, after the hub.
     */
    public function test_activity_without_ai_tools_is_not_sent_to_the_hub(): void {
        global $USER;
        if (!class_exists(\local_aihub\ai::class)) {
            $this->markTestSkipped('local_aihub is not installed.');
        }
        $this->resetAfterTest();
        $this->setAdminUser();
        \core_ai\manager::user_policy_accepted((int) $USER->id, \context_system::instance()->id);
        set_config('gemini_key', 'site-gemini', 'local_aihub');
        $client = new class extends \local_aihub\local\client {
            /** @var int Number of requests the hub received. */
            public int $calls = 0;

            #[\Override]
            public function generate_text(string $system, string $user, bool $jsonmode = false, ?int $userid = null): array {
                $this->calls++;
                return ['success' => true, 'data' => '{}', 'provider' => 'Stub', 'model' => '', 'keysource' => 'site',
                    'message' => '', 'attempts' => []];
            }
        };
        \local_aihub\ai::set_client_for_testing($client);

        $course = $this->getDataGenerator()->create_course();
        $cm = $this->getDataGenerator()->create_module('playervideo', ['course' => $course->id]);
        $context = \context_module::instance($cm->cmid);
        $this->assertTrue(ai_service::has_ai_source($context));
        $this->assertTrue(ai_service::generate('Prompt', 'Test', $context)['success']);
        $this->assertSame(1, $client->calls);

        $this->turn_ai_off($course);
        $this->assertFalse(ai_service::has_ai_source($context));
        try {
            ai_service::generate('Prompt', 'Test', $context);
            $this->fail('A request was sent from a course with the AI tools turned off.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_aidisabledincourse', $e->errorcode);
        }
        $this->assertSame(1, $client->calls);
    }

    /**
     * A web service tells the teacher the AI tools are off, instead of saying no AI is configured.
     */
    public function test_web_service_names_the_course_switch(): void {
        $this->resetAfterTest();
        $course = $this->getDataGenerator()->create_course();
        $teacher = $this->getDataGenerator()->create_user();
        $this->getDataGenerator()->enrol_user($teacher->id, $course->id, 'editingteacher');
        $this->setUser($teacher);
        $instance = $this->getDataGenerator()->create_module('playervideo', ['course' => $course->id]);
        $this->turn_ai_off($course);

        $_POST['sesskey'] = sesskey();
        $result = external_api::call_external_function('mod_playervideo_generate_question_ai', [
            'playervideoid' => $instance->id,
            'timestamp' => 10,
            'context' => '',
            'qtype' => 'multichoice',
        ]);

        $this->assertTrue($result['error']);
        $this->assertSame('error_aidisabledincourse', $result['exception']->errorcode);
    }

    /**
     * Turns the AI tools off in a course, or skips the test where Moodle has no such switch (4.5).
     *
     * @param \stdClass $course The course.
     */
    private function turn_ai_off(\stdClass $course): void {
        global $DB;
        if (!method_exists(\core_ai\manager::class, 'is_action_enabled_in_context')) {
            $this->markTestSkipped('This Moodle version has no course switch for the AI tools.');
        }
        $DB->set_field('course', 'enableaitools', 0, ['id' => $course->id]);
    }
}
