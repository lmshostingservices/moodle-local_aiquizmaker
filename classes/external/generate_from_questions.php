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
 * Generate complete questions from the teacher's own question texts.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class generate_from_questions extends action_base {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'cmid' => new external_value(PARAM_INT, 'Quiz course module id, 0 when none', VALUE_DEFAULT, 0),
            'courseid' => new external_value(PARAM_INT, 'Course id, 0 when none', VALUE_DEFAULT, 0),
            'questions' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Questions, JSON encoded',
                VALUE_DEFAULT,
                null
            ),
            'orderedLayout' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Question and heading order, JSON encoded',
                VALUE_DEFAULT,
                null
            ),
            'previousQuestionText' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Earlier versions of the question to avoid',
                VALUE_DEFAULT,
                null
            ),
            'workplaceContextEnabled' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                '1 when workplace context is on',
                VALUE_DEFAULT,
                null
            ),
            'country' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Country',
                VALUE_DEFAULT,
                null
            ),
            'state' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'State or region',
                VALUE_DEFAULT,
                null
            ),
            'industry' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Industry',
                VALUE_DEFAULT,
                null
            ),
            'industryDetails' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Industry details',
                VALUE_DEFAULT,
                null
            ),
            'jobTitle' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Job title',
                VALUE_DEFAULT,
                null
            ),
            'jobLevel' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Job level',
                VALUE_DEFAULT,
                null
            ),
            'educationType' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Education type (vet or academic)',
                VALUE_DEFAULT,
                null
            ),
            'educationLevel' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Education level',
                VALUE_DEFAULT,
                null
            ),
            'extraInstructions' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Extra instructions for the AI',
                VALUE_DEFAULT,
                null
            ),
            'pastedContent' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Pasted learning content',
                VALUE_DEFAULT,
                null
            ),
            'language' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Language code for the AI output',
                VALUE_DEFAULT,
                null
            ),
            'moodleQuestionTypes' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Moodle question types, JSON encoded list',
                VALUE_DEFAULT,
                null
            ),
            'selfMarkingStyles' => new external_value(
                PARAM_RAW, // Pipeline-ignore: PARAM_RAW cleaned or JSON-decoded in actions::run.
                'Self-marking styles, JSON encoded list',
                VALUE_DEFAULT,
                null
            ),
        ]);
    }

    /**
     * Generate complete questions from the teacher's own question texts.
     *
     * @param int $cmid Quiz course module id
     * @param int $courseid Course id
     * @param ?string $questions Questions, JSON encoded
     * @param ?string $orderedlayout Question and heading order, JSON encoded
     * @param ?string $previousquestiontext Earlier versions of the question to avoid
     * @param ?string $workplacecontextenabled 1 when workplace context is on
     * @param ?string $country Country
     * @param ?string $state State or region
     * @param ?string $industry Industry
     * @param ?string $industrydetails Industry details
     * @param ?string $jobtitle Job title
     * @param ?string $joblevel Job level
     * @param ?string $educationtype Education type (vet or academic)
     * @param ?string $educationlevel Education level
     * @param ?string $extrainstructions Extra instructions for the AI
     * @param ?string $pastedcontent Pasted learning content
     * @param ?string $language Language code for the AI output
     * @param ?string $moodlequestiontypes Moodle question types, JSON encoded list
     * @param ?string $selfmarkingstyles Self-marking styles, JSON encoded list
     * @return array
     */
    public static function execute(
        int $cmid = 0,
        int $courseid = 0,
        ?string $questions = null,
        ?string $orderedlayout = null,
        ?string $previousquestiontext = null,
        ?string $workplacecontextenabled = null,
        ?string $country = null,
        ?string $state = null,
        ?string $industry = null,
        ?string $industrydetails = null,
        ?string $jobtitle = null,
        ?string $joblevel = null,
        ?string $educationtype = null,
        ?string $educationlevel = null,
        ?string $extrainstructions = null,
        ?string $pastedcontent = null,
        ?string $language = null,
        ?string $moodlequestiontypes = null,
        ?string $selfmarkingstyles = null,
    ): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'cmid' => $cmid,
            'courseid' => $courseid,
            'questions' => $questions,
            'orderedLayout' => $orderedlayout,
            'previousQuestionText' => $previousquestiontext,
            'workplaceContextEnabled' => $workplacecontextenabled,
            'country' => $country,
            'state' => $state,
            'industry' => $industry,
            'industryDetails' => $industrydetails,
            'jobTitle' => $jobtitle,
            'jobLevel' => $joblevel,
            'educationType' => $educationtype,
            'educationLevel' => $educationlevel,
            'extraInstructions' => $extrainstructions,
            'pastedContent' => $pastedcontent,
            'language' => $language,
            'moodleQuestionTypes' => $moodlequestiontypes,
            'selfMarkingStyles' => $selfmarkingstyles,
        ]);
        return self::run_action('generatefromquestions', $params);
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
