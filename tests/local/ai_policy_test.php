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
 * Tests for the AI usage policy check.
 *
 * @package    mod_playervideo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playervideo\local;

/**
 * Tests for the AI usage policy check.
 *
 * @package    mod_playervideo
 * @covers     \mod_playervideo\local\ai_policy
 * @covers     \mod_playervideo\local\ai_service
 */
final class ai_policy_test extends \advanced_testcase {
    /**
     * A user who has not accepted the policy is refused, and let through once they have.
     */
    public function test_user_is_refused_until_they_accept(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();

        $this->assertFalse(ai_policy::agreed((int) $user->id));
        try {
            ai_policy::require_agreed((int) $user->id);
            $this->fail('A user who has not accepted the policy must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_aipolicy', $e->errorcode);
            $this->assertSame('mod_playervideo', $e->module);
        }

        \core_ai\manager::user_policy_accepted((int) $user->id, \context_system::instance()->id);

        $this->assertTrue(ai_policy::agreed((int) $user->id));
        ai_policy::require_agreed((int) $user->id);
    }

    /**
     * A request with no user behind it, such as a scheduled task, is not refused.
     */
    public function test_request_without_user_is_let_through(): void {
        $this->resetAfterTest();
        $this->expectNotToPerformAssertions();

        ai_policy::require_agreed(0);
    }

    /**
     * One user's answer does not count for another.
     */
    public function test_answer_belongs_to_one_user(): void {
        $this->resetAfterTest();
        $accepted = $this->getDataGenerator()->create_user();
        $other = $this->getDataGenerator()->create_user();

        \core_ai\manager::user_policy_accepted((int) $accepted->id, \context_system::instance()->id);

        $this->assertTrue(ai_policy::agreed((int) $accepted->id));
        $this->assertFalse(ai_policy::agreed((int) $other->id));
    }

    /**
     * The AI route of the plugin refuses a user who has not accepted the policy before sending anything.
     *
     * Regression test: only the page asked for the policy, so a direct call reached the provider.
     */
    public function test_ai_request_is_refused_before_the_policy_is_accepted(): void {
        $this->resetAfterTest();
        $user = $this->getDataGenerator()->create_user();
        $this->setUser($user);

        try {
            ai_service::generate('prompt', 'label', \context_system::instance());
            $this->fail('A user who has not accepted the policy must be refused.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_aipolicy', $e->errorcode);
        }
    }
}
