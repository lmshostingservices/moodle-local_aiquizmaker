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

use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;

/**
 * Extract assessment criteria from pasted content.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class extract_criteria extends action_base {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Quiz course module id, 0 when none', VALUE_DEFAULT, 0),
            'courseid' => new external_value(PARAM_INT, 'Course id, 0 when none', VALUE_DEFAULT, 0),
            'pastedContent' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Pasted learning content',
                VALUE_DEFAULT,
                null
            ),
            'educationType' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Education type (vet or academic)',
                VALUE_DEFAULT,
                null
            ),
        ]);
    }

    /**
     * Extract assessment criteria from pasted content.
     *
     * @param int $cmid Quiz course module id
     * @param int $courseid Course id
     * @param ?string $pastedcontent Pasted learning content
     * @param ?string $educationtype Education type (vet or academic)
     * @return array
     */
    public static function execute(
        int $cmid = 0,
        int $courseid = 0,
        ?string $pastedcontent = null,
        ?string $educationtype = null,
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'courseid' => $courseid,
            'pastedContent' => $pastedcontent,
            'educationType' => $educationtype,
        ]);
        return self::run_action('extractcriteria', $params);
    }

    /**
     * Returns.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return self::result_structure();
    }
}
