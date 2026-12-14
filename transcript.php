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
 * Text-only linear document alternative to the video player, for a student using a screen
 * reader — a first-class route, not an adaptation of the video screen.
 *
 * @package    mod_playervideo
 * @copyright  2026 Jean Lúcio
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');

use mod_playervideo\local\ai_service;
use mod_playervideo\local\attempt_manager;
use mod_playervideo\local\transcript_service;

$id = required_param('id', PARAM_INT);
$cm = get_coursemodule_from_id('playervideo', $id, 0, false, MUST_EXIST);
$course = $DB->get_record('course', ['id' => $cm->course], '*', MUST_EXIST);
$instance = $DB->get_record('playervideo', ['id' => $cm->instance], '*', MUST_EXIST);
$context = context_module::instance($cm->id);

require_login($course, true, $cm);
require_capability('mod/playervideo:attempt', $context);

$userid = (int) $USER->id;

$PAGE->set_url('/mod/playervideo/transcript.php', ['id' => $cm->id]);
$PAGE->set_title($instance->name);
$PAGE->set_heading($course->fullname);
$PAGE->set_pagelayout('incourse');

$blocks = transcript_service::build_document($instance, $context);

// The attempt is never opened just by loading this page — mirroring the video route, where
// mod_playervideo_start_attempt (and any PlayerHUD retry cost it charges) only fires on the
// student's first play click, never speculatively. transcript.js renders the document read-only
// and calls start_attempt only when the student presses "Start attempt"/"Resume attempt".
$openattempt = attempt_manager::get_open_attempt($instance->id, $userid);
$hasopenattempt = $openattempt !== null && $openattempt->status === 'inprogress';

$transcriptdata = [
    'playervideoid' => (int) $instance->id,
    'blocks' => $blocks,
    'hasopenattempt' => $hasopenattempt,
    'canstartnew' => attempt_manager::can_start_new_attempt($instance->id, $userid, (int) $instance->maxattempts),
    // Same notice as on the video page: an open answer may reach an AI service through the teacher.
    'aicorrection' => ai_service::correction_available($context),
];

echo $OUTPUT->header();
echo html_writer::tag(
    'script',
    json_encode($transcriptdata, JSON_HEX_TAG | JSON_HEX_AMP),
    ['type' => 'application/json', 'id' => 'playervideo-transcript-data']
);
echo $OUTPUT->render_from_template('mod_playervideo/transcript', [
    'backtovideourl' => (new moodle_url('/mod/playervideo/view.php', ['id' => $cm->id]))->out(false),
]);

$PAGE->requires->js_call_amd('mod_playervideo/transcript', 'init', []);

echo $OUTPUT->footer();
