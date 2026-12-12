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

namespace local_aiquizmaker\local;

use context_course;
use context_module;
use context_system;

/**
 * Finds the question bank categories a teacher can save generated questions to.
 *
 * Up to Moodle 4.5 question categories belong to course (and system) contexts. From Moodle 5.0
 * they belong to question bank activities (mod_qbank) and to each quiz's own bank, so the
 * categories are read from the module contexts of those activities in the course.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class question_banks {
    /**
     * Whether question banks are activities (Moodle 5.0 and later).
     *
     * @return bool
     */
    public static function banks_are_activities(): bool {
        return defined('FEATURE_PUBLISHES_QUESTIONS');
    }

    /**
     * The categories, in the courses given, where the user may add questions.
     *
     * @param \stdClass[] $courses Course records (id, shortname and fullname at least).
     * @return array List of ['id', 'name', 'course', 'courseid', 'contextid'] for the page script.
     */
    public static function categories(array $courses): array {
        $categories = [];
        foreach ($courses as $course) {
            foreach (self::bank_contexts($course) as [$context, $label]) {
                if (!has_capability('moodle/question:add', $context)) {
                    continue;
                }
                foreach (self::context_categories($context->id) as $cat) {
                    $categories[] = [
                        'id' => (int) $cat->id,
                        'name' => format_string($cat->name, true, ['context' => $context]),
                        'course' => $label,
                        'courseid' => (int) $course->id,
                        'contextid' => (int) $context->id,
                    ];
                }
            }
        }

        // Before Moodle 5.0 site administrators may also keep questions in the system context.
        if (!self::banks_are_activities()) {
            $systemcontext = context_system::instance();
            if (has_capability('moodle/question:add', $systemcontext)) {
                foreach (self::context_categories($systemcontext->id) as $cat) {
                    $categories[] = [
                        'id' => (int) $cat->id,
                        'name' => format_string($cat->name, true, ['context' => $systemcontext]),
                        'course' => get_string('coresystem'),
                        'courseid' => 0,
                        'contextid' => (int) $systemcontext->id,
                    ];
                }
            }
        }
        return $categories;
    }

    /**
     * The question bank contexts of one course, each with the label shown in the category list.
     *
     * @param \stdClass $course The course.
     * @return array List of [context, label].
     */
    public static function bank_contexts(\stdClass $course): array {
        $coursename = format_string($course->shortname, true, ['context' => context_course::instance($course->id)]);
        if (!self::banks_are_activities()) {
            // The course's default category is created when someone first opens the question bank.
            // Create it now, as core does, so a teacher can save here before ever opening that page.
            $coursecontext = context_course::instance($course->id);
            if (has_capability('moodle/question:add', $coursecontext)) {
                question_make_default_categories([$coursecontext]);
            }
            return [[$coursecontext, $coursename]];
        }

        // A course gets its shared question bank when someone first opens the question bank. Make
        // sure it exists, as core does, so a teacher can save here before ever opening that page.
        $coursecontext = context_course::instance($course->id);
        if (has_capability('moodle/question:add', $coursecontext)) {
            try {
                \core_question\local\bank\question_bank_helper::get_default_open_instance_system_type($course, true);
            } catch (\Throwable $e) {
                debugging('AI Quiz Maker could not create the course question bank: ' . $e->getMessage(), DEBUG_DEVELOPER);
            }
        }

        $contexts = [];
        $modinfo = get_fast_modinfo($course);
        foreach ($modinfo->get_cms() as $cm) {
            if (!empty($cm->deletioninprogress)) {
                continue;
            }
            $shared = plugin_supports('mod', $cm->modname, FEATURE_PUBLISHES_QUESTIONS, false);
            if (!$shared && $cm->modname !== 'quiz') {
                continue;
            }
            $bankcontext = context_module::instance($cm->id);
            if ($shared && has_capability('moodle/question:add', $bankcontext)) {
                // A shared bank always offers its default category.
                question_get_default_category($bankcontext->id, true);
            }
            $contexts[] = [
                $bankcontext,
                $coursename . ': ' . format_string($cm->name, true, ['context' => $bankcontext]),
            ];
        }
        return $contexts;
    }

    /**
     * The categories of one context that questions can be saved to (the hidden "top" category excluded).
     *
     * @param int $contextid The context id.
     * @return \stdClass[]
     */
    private static function context_categories(int $contextid): array {
        global $DB;
        return $DB->get_records_select(
            'question_categories',
            'contextid = :contextid AND parent <> 0',
            ['contextid' => $contextid],
            'sortorder, name'
        );
    }
}
