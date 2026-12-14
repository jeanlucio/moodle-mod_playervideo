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
 * Shared AI routing for PlayerVideo (question generation, open-answer correction, DI summary).
 *
 * @package    mod_playervideo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_playervideo\local;

use context;

/**
 * Thin routing layer over local_aihub (BYOK) with a core_ai fallback, shared by every AI-backed
 * mechanic in this plugin — question generation (point-to-point and batch), open-answer
 * correction suggestions, and easy-read summaries for students with intellectual disabilities.
 *
 * Deliberately holds no prompt-building or response-parsing logic of its own: each caller owns
 * its own prompt and is responsible for treating the returned text as untrusted (validating
 * structure/JSON before using it). Mirrors
 * the routing half of {@see \mod_playerwords\local\ai_word_generator}, generalised because this
 * plugin has more than one AI task instead of just one.
 */
class ai_service {
    /**
     * Returns true when an AI source (hub key or core_ai) is available for the given context.
     *
     * An activity whose course (or the activity itself) has the AI tools turned off has none,
     * whatever source the site offers.
     *
     * @param context $context Context of the activity checking availability.
     * @return bool
     */
    public static function has_ai_source(context $context): bool {
        if (!self::enabled_in_context($context)) {
            return false;
        }
        if (class_exists(\local_aihub\ai::class) && \local_aihub\ai::is_available()) {
            return true;
        }
        return self::has_core_ai();
    }

    /**
     * Tells whether a teacher may ask an AI service for a grading suggestion on a student's open answer.
     *
     * The grading suggestion is the only AI use that sends something a student wrote, so the site can
     * turn it off on its own (mod_playervideo/aicorrection) and keep the AI tools that work on the
     * teacher's content. The notice next to the student's answer field follows the same answer.
     *
     * @param context $context Context of the activity.
     * @return bool
     */
    public static function correction_available(context $context): bool {
        return self::correction_allowed() && self::has_ai_source($context);
    }

    /**
     * Tells whether the site allows AI grading suggestions at all.
     *
     * A site upgraded before the setting existed has no value until an admin saves the settings
     * page; it counts as on, the setting's default.
     *
     * @return bool
     */
    public static function correction_allowed(): bool {
        return get_config('mod_playervideo', 'aicorrection') !== '0';
    }

    /**
     * Tells whether the course (or the activity) of a context has the AI tools turned on.
     *
     * The switch says whether the course accepts AI tools at all, whoever provides them, so it
     * holds for the AI Hub as well as for core_ai: the hub never learns which course a request
     * comes from and cannot check it itself. Core answers from Moodle 5.1; before it there is no
     * such switch and the answer is yes.
     *
     * @param context $context Context of the activity.
     * @return bool
     */
    public static function enabled_in_context(context $context): bool {
        if (!class_exists(\core_ai\manager::class) || !class_exists(\core_ai\aiactions\generate_text::class)) {
            return true;
        }
        try {
            $manager = \core\di::get(\core_ai\manager::class);
        } catch (\Throwable $e) {
            return true;
        }
        if (!method_exists($manager, 'is_action_enabled_in_context')) {
            return true;
        }
        return (bool) $manager->is_action_enabled_in_context($context, \core_ai\aiactions\generate_text::class);
    }

    /**
     * Refuses to go on when the course (or the activity) has the AI tools turned off.
     *
     * Called by the web services before they look for a source, so the teacher reads why nothing
     * can be generated instead of being told that no AI is configured.
     *
     * @param context $context Context of the activity.
     * @return void
     * @throws \moodle_exception When the AI tools are turned off.
     */
    public static function require_enabled_in_context(context $context): void {
        if (!self::enabled_in_context($context)) {
            throw new \moodle_exception('error_aidisabledincourse', 'mod_playervideo');
        }
    }

    /**
     * Generates text, routing to local_aihub first and falling back to core_ai.
     *
     * @param string $prompt The full prompt text.
     * @param string $description Short label of what is being generated, for the hub usage log.
     * @param context $context Context of the activity requesting generation.
     * @param bool $jsonmode Whether to request structured JSON output from local_aihub.
     * @return array Keys: success (bool), data (string), message (string), provider (string).
     * @throws \moodle_exception When the AI tools are turned off in the context, or the user has not
     *         accepted the AI usage policy.
     */
    public static function generate(
        string $prompt,
        string $description,
        context $context,
        bool $jsonmode = true
    ): array {
        global $USER;

        self::require_enabled_in_context($context);
        ai_policy::require_agreed((int) $USER->id);

        $lasterror = ['success' => false, 'message' => '', 'data' => '', 'provider' => ''];

        if (class_exists(\local_aihub\ai::class)) {
            $result = \local_aihub\ai::generate_text('', $prompt, $jsonmode, 'mod_playervideo', $description);
            if (!empty($result['success'])) {
                return $result;
            }
            // Preserve a real failure (e.g. an invalid key) so it is not masked as "no source".
            if (!empty($result['message'])) {
                $lasterror = $result;
            }
        }

        if (self::has_core_ai()) {
            $result = self::call_core_ai($prompt, $context);
            if ($result['success'] || !empty($result['message'])) {
                return $result;
            }
        }

        return $lasterror;
    }

    /**
     * Returns true when the Moodle core_ai subsystem has a text-generation provider enabled.
     *
     * @return bool
     */
    protected static function has_core_ai(): bool {
        if (
            !class_exists(\core_ai\manager::class)
            || !class_exists(\core_ai\aiactions\generate_text::class)
        ) {
            return false;
        }

        try {
            $actionclass = \core_ai\aiactions\generate_text::class;
            $manager = \core\di::get(\core_ai\manager::class);
            $providers = $manager->get_providers_for_actions([$actionclass], true);
            return !empty($providers[$actionclass]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Generates text via the Moodle core_ai subsystem (institutional fallback).
     *
     * The course's switch for the AI tools was checked by generate() before any source.
     *
     * @param string $prompt The prompt text.
     * @param context $context Context of the activity requesting generation.
     * @return array Result with keys: success (bool), data (string), message (string),
     *      provider (string).
     */
    protected static function call_core_ai(string $prompt, context $context): array {
        global $USER;

        try {
            $actionclass = \core_ai\aiactions\generate_text::class;
            $manager = \core\di::get(\core_ai\manager::class);
            $providers = $manager->get_providers_for_actions([$actionclass], true);

            if (empty($providers[$actionclass])) {
                return ['success' => false, 'message' => '', 'data' => '', 'provider' => ''];
            }

            $action = new \core_ai\aiactions\generate_text(
                contextid: $context->id,
                userid: (int) $USER->id,
                prompttext: $prompt,
            );

            $response = $manager->process_action($action);

            if (!$response->get_success()) {
                return ['success' => false, 'message' => 'core_ai: provider returned failure', 'data' => '', 'provider' => ''];
            }

            $data = $response->get_response_data();
            $content = (string) ($data['generatedcontent'] ?? '');

            if ($content === '') {
                return ['success' => false, 'message' => 'core_ai: empty response', 'data' => '', 'provider' => ''];
            }

            return ['success' => true, 'data' => $content, 'message' => '', 'provider' => 'Moodle AI'];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'core_ai: ' . $e->getMessage(), 'data' => '', 'provider' => ''];
        }
    }
}
