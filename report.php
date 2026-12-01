<?php
// This file is part of Moodle - http://moodle.org/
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
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Redirect to the external plagiarism report by dynamically fetching
 * the viewer link from the Originality API.
 *
 * @package    plagiarism_uniwise
 * @copyright  2026 UNIwise
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(dirname(dirname(dirname(__FILE__))) . '/config.php');

$id = required_param('id', PARAM_INT);

require_login();

global $DB, $PAGE, $OUTPUT;

// Load the file record (MUST_EXIST, so never false).
/** @var stdClass $filerecord */
$filerecord = $DB->get_record('plagiarism_uniwise_files', ['id' => $id], '*', MUST_EXIST);

// Check the user has access to the course module.
$cm = get_coursemodule_from_id('', $filerecord->cm, 0, false, MUST_EXIST);
$context = context_module::instance($cm->id);
require_login($cm->course, false, $cm);

// Check report viewing permissions.
require_once($CFG->dirroot . '/plagiarism/uniwise/lib.php');
if (!plagiarism_plugin_uniwise::can_user_view_report($cm->id, (int) $filerecord->userid)) {
    require_capability('plagiarism/uniwise:viewreport', $context);
}

// We need an external ID to fetch the report.
if (empty($filerecord->externalid)) {
    $PAGE->set_url(new moodle_url('/plagiarism/uniwise/report.php', ['id' => $id]));
    $PAGE->set_context($context);
    $PAGE->set_title(get_string('viewreport', 'plagiarism_uniwise'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('report_not_available', 'plagiarism_uniwise'), 'warning');
    echo $OUTPUT->footer();
    die;
}

// Fetch the document from the API to get the current viewer link.
try {
    $client = \plagiarism_uniwise\api_client::create();
    $document = $client->get_submission_status($filerecord->externalid);
} catch (\Exception $e) {
    debugging($e->getMessage(), DEBUG_DEVELOPER);
    // A document deleted from Originality will not come back, so say so instead of asking the user to retry.
    $missing = $e instanceof \plagiarism_uniwise\api_exception && $e->is_not_found();
    if ($missing) {
        plagiarism_uniwise_mark_document_missing($filerecord);
    }
    $PAGE->set_url(new moodle_url('/plagiarism/uniwise/report.php', ['id' => $id]));
    $PAGE->set_context($context);
    $PAGE->set_title(get_string('viewreport', 'plagiarism_uniwise'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(
        get_string($missing ? 'report_deleted' : 'report_fetch_error', 'plagiarism_uniwise'),
        $missing ? 'warning' : 'error'
    );
    echo $OUTPUT->footer();
    die;
}

// Extract the viewer link from the response.
$viewerlink = $document['result']['viewerLink'] ?? $document['viewerLink'] ?? $document['reportUrl'] ?? '';

if (empty($viewerlink)) {
    $PAGE->set_url(new moodle_url('/plagiarism/uniwise/report.php', ['id' => $id]));
    $PAGE->set_context($context);
    $PAGE->set_title(get_string('viewreport', 'plagiarism_uniwise'));
    echo $OUTPUT->header();
    echo $OUTPUT->notification(get_string('report_not_available', 'plagiarism_uniwise'), 'warning');
    echo $OUTPUT->footer();
    die;
}

// Keep the stored status and score in step with what the report will show.
plagiarism_uniwise_update_from_document($filerecord, $document);

// Redirect to the external report viewer.
redirect($viewerlink);
