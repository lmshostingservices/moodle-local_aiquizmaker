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
 * External functions of AI Quiz Maker, called by the tool page through core/ajax.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'local_aiquizmaker_get_credits' => [
        'classname' => \local_aiquizmaker\external\get_credits::class,
        'description' => 'Read the LMS Labs credit balance of the site.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_get_industries' => [
        'classname' => \local_aiquizmaker\external\get_industries::class,
        'description' => 'List the industries offered for workplace context.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_generate_questions' => [
        'classname' => \local_aiquizmaker\external\generate_questions::class,
        'description' => 'Generate questions from assessment criteria.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_generate_from_questions' => [
        'classname' => \local_aiquizmaker\external\generate_from_questions::class,
        'description' => 'Generate complete questions from the teacher\'s own question texts.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_get_categories' => [
        'classname' => \local_aiquizmaker\external\get_categories::class,
        'description' => 'List the question bank categories the user can save questions to.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_create_questions' => [
        'classname' => \local_aiquizmaker\external\create_questions::class,
        'description' => 'Save generated questions in a question bank category.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_get_settings' => [
        'classname' => \local_aiquizmaker\external\get_settings::class,
        'description' => 'Read the site\'s extra instructions for the AI.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_save_settings' => [
        'classname' => \local_aiquizmaker\external\save_settings::class,
        'description' => 'Save the site\'s extra instructions for the AI.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_add_to_quiz' => [
        'classname' => \local_aiquizmaker\external\add_to_quiz::class,
        'description' => 'Add generated questions to the quiz.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_extract_criteria' => [
        'classname' => \local_aiquizmaker\external\extract_criteria::class,
        'description' => 'Extract assessment criteria from pasted content.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
    'local_aiquizmaker_regenerate_question' => [
        'classname' => \local_aiquizmaker\external\regenerate_question::class,
        'description' => 'Generate a new version of one question.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'local/aiquizmaker:use',
    ],
];
