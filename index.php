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
 * AI Quiz Maker tool page.
 *
 * Opened from a quiz (cmid), from a course (courseid), or from the site navigation by users
 * who hold local/aiquizmaker:use for the whole site. A teacher who opens it with neither a
 * quiz nor a course is offered the courses where they may use it.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/local/aiquizmaker/locallib.php');

$cmid = optional_param('cmid', 0, PARAM_INT);
$courseid = optional_param('courseid', 0, PARAM_INT);
$quizname = '';

if ($cmid) {
    [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
    require_login($course, false, $cm);
    $context = context_module::instance($cm->id);
    require_capability('local/aiquizmaker:use', $context);
    require_capability('mod/quiz:manage', $context);
    $quizname = $cm->name;
    $courseid = (int) $course->id;
    $url = new moodle_url('/local/aiquizmaker/index.php', ['cmid' => $cm->id]);
} else if ($courseid && $courseid != SITEID) {
    $course = get_course($courseid);
    require_login($course, false);
    $context = context_course::instance($course->id);
    require_capability('local/aiquizmaker:use', $context);
    require_capability('moodle/question:add', $context);
    $url = new moodle_url('/local/aiquizmaker/index.php', ['courseid' => $course->id]);
} else {
    require_login();
    $context = context_system::instance();
    $courseid = 0;
    $url = new moodle_url('/local/aiquizmaker/index.php');
}

$PAGE->set_context($context);
$PAGE->set_url($url);
$PAGE->set_title(get_string('page_title', 'local_aiquizmaker'));
$PAGE->set_pagelayout($context->contextlevel == CONTEXT_SYSTEM ? 'standard' : 'incourse');
if ($context->contextlevel == CONTEXT_SYSTEM) {
    $PAGE->set_heading(get_string('pluginname', 'local_aiquizmaker'));
} else {
    $PAGE->set_heading(format_string($PAGE->course->fullname, true, ['context' => $context]));
}

// Opened from the site without the site-wide capability: offer the user's courses.
if ($context->contextlevel == CONTEXT_SYSTEM && !has_capability('local/aiquizmaker:use', $context)) {
    $courses = [];
    $mycourses = get_user_capability_course('local/aiquizmaker:use', null, true, 'shortname,fullname', 'fullname ASC');
    foreach ($mycourses ?: [] as $mycourse) {
        $coursecontext = context_course::instance($mycourse->id);
        if (!has_capability('moodle/question:add', $coursecontext)) {
            continue;
        }
        $courses[] = [
            'name' => format_string($mycourse->fullname, true, ['context' => $coursecontext]),
            'url' => (new moodle_url('/local/aiquizmaker/index.php', ['courseid' => $mycourse->id]))->out(false),
        ];
    }
    if (!$courses) {
        throw new required_capability_exception($context, 'local/aiquizmaker:use', 'nopermissions', '');
    }
    echo $OUTPUT->header();
    echo $OUTPUT->render_from_template('local_aiquizmaker/choose_course', ['courses' => $courses]);
    echo $OUTPUT->footer();
    die();
}

// The site's language, so the AI writes in it ('en_au' becomes 'en-AU').
$userlang = str_replace('_', '-', current_language());

$PAGE->requires->js_call_amd('local_aiquizmaker/aiquizmaker', 'init', [[
    'cmid' => $cmid,
    'courseid' => $courseid,
    'quizname' => $quizname,
    'language' => $userlang,
]]);

// Strings the page script builds its cards, dialogs and messages with.
$jsstrings = array_filter(
    array_keys(get_string_manager()->load_component_strings('local_aiquizmaker', 'en')),
    function ($key) {
        return strpos($key, 'js_') === 0;
    }
);
$PAGE->requires->strings_for_js(array_values($jsstrings), 'local_aiquizmaker');

[$siteid, $apikey] = local_aiquizmaker_credentials();
$byok = \local_aiquizmaker\local\byok::enabled();

$countoptions = [];
for ($i = 1; $i <= 10; $i++) {
    $countoptions[] = [
        'value' => $i,
        'label' => get_string($i === 1 ? 'question_singular' : 'question_plural', 'local_aiquizmaker', $i),
    ];
}
$helpercounts = [];
for ($n = 1; $n <= 50; $n++) {
    $helpercounts[] = ['value' => $n, 'selected' => $n === 10];
}
// Values are sent to the AI as they are; labels are translated.
$helperlevels = [];
$levelkeys = [
    '' => 'helper_level_any',
    'Certificate II' => 'helper_level_cert2',
    'Certificate III' => 'helper_level_cert3',
    'Certificate IV' => 'helper_level_cert4',
    'Diploma' => 'helper_level_diploma',
    'Advanced Diploma' => 'helper_level_advdiploma',
    'Graduate Certificate' => 'helper_level_gradcert',
    'Undergraduate' => 'helper_level_undergrad12',
    'Degree' => 'helper_level_undergrad34',
    'Postgraduate' => 'helper_level_postgrad',
];
foreach ($levelkeys as $value => $key) {
    $helperlevels[] = ['value' => $value, 'label' => get_string($key, 'local_aiquizmaker')];
}
$joblevels = [];
$jobkeys = [
    'Entry Level' => 'joblevel_entry',
    'Intermediate' => 'joblevel_intermediate',
    'Senior' => 'joblevel_senior',
    'Supervisor' => 'joblevel_supervisor',
    'Manager' => 'joblevel_manager',
    'Executive' => 'joblevel_executive',
];
foreach ($jobkeys as $value => $key) {
    $joblevels[] = ['value' => $value, 'label' => get_string($key, 'local_aiquizmaker')];
}

$templatedata = [
    'byok' => $byok,
    'notconfigured' => !$byok && (empty($siteid) || empty($apikey)),
    'quiztargetmessage' => $quizname
        ? get_string('quiz_target_message', 'local_aiquizmaker', format_string($quizname, true, ['context' => $context]))
        : '',
    'clearurl' => (new moodle_url('/local/aiquizmaker/index.php', $courseid ? ['courseid' => $courseid] : []))->out(false),
    'countoptions' => $countoptions,
    'helpercounts' => $helpercounts,
    'helperlevels' => $helperlevels,
    'joblevels' => $joblevels,
];

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('local_aiquizmaker/main', $templatedata);
echo $OUTPUT->footer();
