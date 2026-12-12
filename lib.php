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
 * Library functions for AI Quiz Maker local plugin.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// FIX-AIQM-REDECL (v3.16.88): Guard both navigation hooks with function_exists()
// so that sites that still have the old local_essaymaker plugin installed alongside
// local_aiquizmaker do not crash with a fatal "Cannot redeclare" error.
// The old local_essaymaker/lib.php (distributed during the rename transition)
// contained these same function names — having both plugins on disk caused PHP to
// try to declare local_aiquizmaker_extend_navigation() twice, throwing a 500.
// Wrapping with function_exists() makes the load order irrelevant; whichever
// plugin is loaded first wins, and the second declaration is silently skipped.
// Both functions are identical in behaviour so functionality is unaffected.

if (!function_exists('local_aiquizmaker_extend_navigation')) {
    /**
     * Add the AI Quiz Maker link to the navigation.
     *
     * Inside a course the link goes to the course's navigation for users who hold
     * local/aiquizmaker:use and moodle/question:add in that course. Outside a course it is shown
     * only to users who hold the capability for the whole site.
     *
     * @param navigation_node $navigation The navigation node to extend.
     */
    function local_aiquizmaker_extend_navigation(navigation_node $navigation) {
        global $PAGE;

        $course = $PAGE->course;
        if ($course && (int) $course->id !== (int) SITEID) {
            $context = context_course::instance($course->id);
            if (!has_all_capabilities(['local/aiquizmaker:use', 'moodle/question:add'], $context)) {
                return;
            }
            $parent = $navigation->find($course->id, navigation_node::TYPE_COURSE);
            if (!$parent) {
                return;
            }
            $parent->add(
                get_string('pluginname', 'local_aiquizmaker'),
                new moodle_url('/local/aiquizmaker/index.php', ['courseid' => $course->id]),
                navigation_node::TYPE_CUSTOM,
                null,
                'local_aiquizmaker',
                new pix_icon('i/edit', '')
            );
            return;
        }

        if (!has_capability('local/aiquizmaker:use', context_system::instance())) {
            return;
        }
        $navigation->add(
            get_string('pluginname', 'local_aiquizmaker'),
            new moodle_url('/local/aiquizmaker/index.php'),
            navigation_node::TYPE_CUSTOM,
            null,
            'local_aiquizmaker',
            new pix_icon('i/edit', '')
        );
    }
}

if (!function_exists('local_aiquizmaker_extend_settings_navigation')) {
    /**
     * Add the AI Quiz Maker link to a quiz's settings menu.
     *
     * Shown to users who hold local/aiquizmaker:use and mod/quiz:manage in that quiz, the same
     * checks the tool applies before it adds questions to the quiz.
     *
     * @param settings_navigation $settingsnav The settings navigation object.
     * @param context $context The context of the page.
     */
    function local_aiquizmaker_extend_settings_navigation(settings_navigation $settingsnav, context $context) {
        if (!$context instanceof context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('quiz', $context->instanceid, 0, false, IGNORE_MISSING);
        if (!$cm) {
            return;
        }
        if (!has_all_capabilities(['local/aiquizmaker:use', 'mod/quiz:manage'], $context)) {
            return;
        }
        $modulesettings = $settingsnav->find('modulesettings', navigation_node::TYPE_SETTING);
        if (!$modulesettings) {
            return;
        }
        $modulesettings->add(
            get_string('pluginname', 'local_aiquizmaker'),
            new moodle_url('/local/aiquizmaker/index.php', ['cmid' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'local_aiquizmaker_settings',
            new pix_icon('i/edit', '')
        );
    }
}

/**
 * Add the AI Quiz Maker link to the course's "More" menu.
 *
 * Shown to users who hold local/aiquizmaker:use and moodle/question:add in the course.
 *
 * @param navigation_node $navigation The course navigation node.
 * @param stdClass $course The course.
 * @param context $context The course context.
 */
function local_aiquizmaker_extend_navigation_course(navigation_node $navigation, stdClass $course, context $context) {
    if (!has_all_capabilities(['local/aiquizmaker:use', 'moodle/question:add'], $context)) {
        return;
    }
    $navigation->add(
        get_string('pluginname', 'local_aiquizmaker'),
        new moodle_url('/local/aiquizmaker/index.php', ['courseid' => $course->id]),
        navigation_node::TYPE_SETTING,
        null,
        'local_aiquizmaker_course',
        new pix_icon('i/edit', '')
    );
}
