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
 * The site's AI usage policy, as the core keeps it.
 *
 * @package    mod_playervideo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playervideo\local;

/**
 * Whether a user has accepted the site's AI usage policy.
 *
 * What a user sends through an AI feature reaches an external provider, through the AI Hub or the AI subsystem of
 * the core, so the policy of the core is shown before the first use, as the AI placements of the core do, and the
 * server checks the answer again before sending anything: the dialogue alone would not stop a direct call to a web
 * service. The core keeps the answer, once per user for the whole site.
 */
final class ai_policy {
    /**
     * Tells whether a user has accepted the policy.
     *
     * A Moodle without the policy has nothing to accept.
     *
     * @param int $userid The user.
     * @return bool
     */
    public static function agreed(int $userid): bool {
        if (!class_exists(\core_ai\manager::class) || !method_exists(\core_ai\manager::class, 'get_user_policy_status')) {
            return true;
        }
        return (bool) \core_ai\manager::get_user_policy_status($userid);
    }

    /**
     * Stops an AI request from a user who has not accepted the policy.
     *
     * A request with no user behind it (a scheduled task) is let through: nobody is there to be asked, and the
     * person who set the work up was asked when they did.
     *
     * @param int $userid The user making the request; 0 when none.
     * @return void
     * @throws \moodle_exception When the user has not accepted the policy.
     */
    public static function require_agreed(int $userid): void {
        if ($userid > 0 && !self::agreed($userid)) {
            throw new \moodle_exception('error_aipolicy', 'mod_playervideo');
        }
    }
}
