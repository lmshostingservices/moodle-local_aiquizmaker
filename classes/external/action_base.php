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

namespace local_aiquizmaker\external;

use context;
use context_course;
use context_module;
use context_system;
use core_external\external_api;
use core_external\external_single_structure;
use core_external\external_value;
use local_aiquizmaker\local\actions;

/**
 * Shared parts of the AI Quiz Maker external functions.
 *
 * Every function names the quiz (cmid) or the course (courseid) the tool was opened from. The
 * context is resolved from those, validated, and local/aiquizmaker:use is checked there, so an
 * editing teacher can use the tool in their own courses. Actions that write to a quiz or a
 * question bank also check the capabilities of that quiz or category.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
abstract class action_base extends external_api {
    /**
     * The context the tool runs in: the quiz, else the course, else the site.
     *
     * @param int $cmid Quiz course module id, or 0.
     * @param int $courseid Course id, or 0.
     * @return context
     */
    public static function tool_context(int $cmid, int $courseid): context {
        if ($cmid > 0) {
            $cm = get_coursemodule_from_id('quiz', $cmid, 0, false, MUST_EXIST);
            return context_module::instance($cm->id);
        }
        if ($courseid > 0 && $courseid != SITEID) {
            return context_course::instance($courseid);
        }
        return context_system::instance();
    }

    /**
     * Validate the context and capability, then run the action.
     *
     * @param string $action The action name.
     * @param array $params The validated parameters.
     * @return array ['data' => JSON encoded answer]
     */
    protected static function run_action(string $action, array $params): array {
        $context = self::tool_context((int) ($params['cmid'] ?? 0), (int) ($params['courseid'] ?? 0));
        self::validate_context($context);
        require_capability('local/aiquizmaker:use', $context);

        // AI calls can take minutes: release the session lock so the teacher's other pages keep working.
        \core\session\manager::write_close();

        $result = actions::run($action, $params, $context);
        return ['data' => json_encode($result)];
    }

    /**
     * The answer of every function: the action's result as JSON, read by the page script.
     *
     * @return external_single_structure
     */
    protected static function result_structure(): external_single_structure {
        return new external_single_structure([
            'data' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW JSON answer built by json_encode().
                'The result, JSON encoded'
            ),
        ]);
    }
}
