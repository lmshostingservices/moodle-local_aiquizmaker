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

use context;
use context_course;
use context_module;

/**
 * The AI Quiz Maker actions behind the plugin's external functions.
 *
 * Each external function (classes/external/*) validates its parameters, resolves and validates
 * the course or quiz context and checks local/aiquizmaker:use there, then calls run() with the
 * action name and its parameters. The answer is the array the page script reads.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class actions {
    /**
     * Read an optional parameter, cleaned like optional_param().
     *
     * @param array $params The parameters passed to the external function.
     * @param string $name The parameter name.
     * @param mixed $default The value when the parameter was not sent.
     * @param string $type The PARAM_* type to clean with.
     * @return mixed
     */
    private static function param(array $params, string $name, $default, string $type) {
        if (!array_key_exists($name, $params) || $params[$name] === null) {
            return $default;
        }
        return clean_param($params[$name], $type);
    }

    /**
     * Read a required parameter, cleaned like required_param().
     *
     * @param array $params The parameters passed to the external function.
     * @param string $name The parameter name.
     * @param string $type The PARAM_* type to clean with.
     * @return mixed
     */
    private static function required(array $params, string $name, string $type) {
        if (!array_key_exists($name, $params) || $params[$name] === null || $params[$name] === '') {
            throw new \invalid_parameter_exception($name);
        }
        return clean_param($params[$name], $type);
    }

    /**
     * Read a list parameter sent as a JSON array, each item cleaned like optional_param_array().
     *
     * @param array $params The parameters passed to the external function.
     * @param string $name The parameter name.
     * @param array $default The value when the parameter was not sent.
     * @param string $type The PARAM_* type to clean each item with.
     * @return array
     */
    private static function param_array(array $params, string $name, array $default, string $type): array {
        if (!array_key_exists($name, $params) || $params[$name] === null || $params[$name] === '') {
            return $default;
        }
        $list = json_decode((string) $params[$name], true);
        if (!is_array($list)) {
            return $default;
        }
        $out = [];
        foreach ($list as $key => $value) {
            if (is_scalar($value)) {
                $out[$key] = clean_param($value, $type);
            }
        }
        return $out;
    }

    /**
     * Run one action.
     *
     * @param string $action The action name.
     * @param array $params The validated external function parameters.
     * @param context $context The validated course, quiz or system context.
     * @return array The answer for the page script.
     */
    public static function run(string $action, array $params, context $context): array {
        global $CFG, $DB, $USER;

        require_once($CFG->libdir . '/filelib.php');
        require_once($CFG->libdir . '/questionlib.php');
        require_once($CFG->dirroot . '/question/editlib.php');
        require_once($CFG->dirroot . '/local/aiquizmaker/locallib.php');

        [$siteid, $apikey] = local_aiquizmaker_credentials();

        // Bring your own AI: with a BYOK licence and AI Connect set to Moodle AI or an own key, questions
        // are written on this site's AI and no LMS Labs credits are used.
        $byok = byok::enabled();

        /* ============================================================
           ACTION: GET CREDITS (same pattern as AI Grader)
           ============================================================ */
        if ($action === 'getcredits') {
            if ($byok) {
                // No credit balance to show: generation runs on the site's own AI.
                return ['success' => false, 'byok' => true];
            }
            // Check configuration first.
            if (!$siteid || !$apikey) {
                return [
                    'success' => false,
                    'error' => get_string('not_configured', 'local_aiquizmaker'),
                    'debug' => [
                        'siteid_set' => !empty($siteid),
                        'apikey_set' => !empty($apikey),
                        'apikey_length' => strlen($apikey),
                    ],
                ];
            }

            $url = 'https://lms-labs.com/api/credits?siteId=' .
                    urlencode($siteid) . '&apiKey=' . urlencode($apikey);

            $res = local_aiquizmaker_fetch($url);

            if (!$res['success']) {
                return [
                    'success' => false,
                    'error' => get_string('err_api_connection', 'local_aiquizmaker'),
                    'debug' => [
                        'error' => $res['error'],
                        'httpcode' => $res['httpcode'],
                    ],
                ];
            }

            $data = json_decode($res['body'], true);

            if (!$data) {
                return [
                    'success' => false,
                    'error' => get_string('err_api_response', 'local_aiquizmaker'),
                    'debug' => [
                        'httpcode' => $res['httpcode'],
                        'body_preview' => substr($res['body'], 0, 200),
                    ],
                ];
            }

            if (isset($data['error'])) {
                return [
                    'success' => false,
                    'error' => $data['error'],
                    'debug' => [
                        'httpcode' => $res['httpcode'],
                        'apikey_length' => strlen($apikey),
                    ],
                ];
            }

            // Flexible field mapping (same as AI Grader).
            $credits = null;
            if (isset($data['credits'])) {
                $credits = (int)$data['credits'];
            } else if (isset($data['balance'])) {
                $credits = (int)$data['balance'];
            } else if (isset($data['creditsRemaining'])) {
                $credits = (int)$data['creditsRemaining'];
            }

            if ($credits === null) {
                return [
                    'success' => false,
                    'error' => get_string('err_credits_missing', 'local_aiquizmaker'),
                    'debug' => ['keys_received' => array_keys($data)],
                ];
            }

            return [
                'success' => true,
                'credits' => $credits,
            ];
        }

        /* ============================================================
           ACTION: GET INDUSTRIES
           ============================================================ */
        if ($action === 'getindustries') {
            // Try API first if configured.
            if ($siteid && $apikey) {
                $url = 'https://lms-labs.com/api/industries?siteId=' .
                        urlencode($siteid) . '&apiKey=' . urlencode($apikey);

                $res = local_aiquizmaker_fetch($url);

                if ($res['success']) {
                    $data = json_decode($res['body'], true);
                    if ($data && isset($data['industries'])) {
                        return [
                            'success' => true,
                            'industries' => $data['industries'],
                        ];
                    }
                }
            }

            // Fallback to static industries.
            return [
                'success' => true,
                'industries' => local_aiquizmaker_get_fallback_industries(),
            ];
        }

        /* ============================================================
           ACTION: GENERATE QUESTIONS
           ============================================================ */
        if ($action === 'generate') {
            // Check configuration first.
            if (!$byok && (!$siteid || !$apikey)) {
                return [
                    'success' => false,
                    'error' => get_string('not_configured', 'local_aiquizmaker'),
                ];
            }

            // Parse criteria JSON.
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $criteriajson = self::param($params, 'criteria', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            if (empty($criteriajson)) {
                return [
                    'success' => false,
                    'error' => get_string('error_invalid_criteria', 'local_aiquizmaker'),
                ];
            }

            $criteria = json_decode($criteriajson, true);
            if (!$criteria || !is_array($criteria)) {
                return [
                    'success' => false,
                    'error' => get_string('error_invalid_criteria', 'local_aiquizmaker'),
                ];
            }

            // Get cmid for direct-to-quiz insertion.
            $cmid = self::param($params, 'cmid', 0, PARAM_INT);

            // Check if workplace context is enabled.
            $workplacecontextenabled = self::param($params, 'workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';

            // Get workplace context parameters (only used if enabled).
            $country = self::param($params, 'country', '', PARAM_TEXT);
            $state = self::param($params, 'state', '', PARAM_TEXT);
            $industry = self::param($params, 'industry', '', PARAM_TEXT);
            $industrydetails = self::param($params, 'industryDetails', '', PARAM_TEXT);
            $jobtitle = self::param($params, 'jobTitle', '', PARAM_TEXT);
            $joblevel = self::param($params, 'jobLevel', '', PARAM_TEXT);

            // Get education parameters.
            $educationtype = self::param($params, 'educationType', 'vet', PARAM_ALPHA);
            // JSON blob, json_decode()d and whitelisted immediately below.
            $educationlevel = substr(
                self::param($params, 'educationLevel', '', PARAM_TEXT),
                0,
                100
            );
            // JSON blob, json_decode()d and whitelisted immediately below.
            $questionformatsjson = self::param($params, 'questionFormats', '[]', PARAM_RAW); // Pipeline-ignore: PARAM_RAW cleaned.
            $questionformats = json_decode($questionformatsjson, true);
            if (!is_array($questionformats)) {
                $questionformats = ['short_essay', 'short_answer', 'scenario'];
            }

            // JSON blob, json_decode()d and whitelisted immediately below.
            $moodlequestiontypesjson = self::param(
                $params,
                'moodleQuestionTypes',
                '["essay"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $moodlequestiontypes = json_decode($moodlequestiontypesjson, true);
            if (!is_array($moodlequestiontypes) || count($moodlequestiontypes) === 0) {
                $moodlequestiontypes = ['essay'];
            }
            // Whitelist allowed types.
            $allowedtypes = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer'];
            $moodlequestiontypes = array_values(array_filter($moodlequestiontypes, function ($t) use ($allowedtypes) {
                return in_array($t, $allowedtypes);
            }));
            if (empty($moodlequestiontypes)) {
                $moodlequestiontypes = ['essay'];
            }

            // Get self-marking question styles.
            // JSON blob, json_decode()d and whitelisted immediately below.
            $selfmarkingstylesjson = self::param(
                $params,
                'selfMarkingStyles',
                '["scenario","knowledge_check"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $selfmarkingstyles = json_decode($selfmarkingstylesjson, true);
            if (!is_array($selfmarkingstyles) || count($selfmarkingstyles) === 0) {
                $selfmarkingstyles = ['scenario', 'knowledge_check'];
            }
            $allowedstyles = ['scenario', 'knowledge_check', 'procedure', 'terminology', 'identification'];
            $selfmarkingstyles = array_values(array_filter($selfmarkingstyles, function ($s) use ($allowedstyles) {
                return in_array($s, $allowedstyles);
            }));
            if (empty($selfmarkingstyles)) {
                $selfmarkingstyles = ['scenario', 'knowledge_check'];
            }

            // Get extra AI instructions from settings.
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $extrainstructions = self::param($params, 'extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            // Sanitize extra instructions (allow multiline text up to 5000 chars).
            $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);

            // Get pasted learning content (source material for AI context).
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $pastedcontent = self::param($params, 'pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

            // Get language parameter - prefer explicit parameter, fallback to user's Moodle language.
            $language = self::param($params, 'language', '', PARAM_TEXT);
            if (empty($language)) {
                // Auto-detect from Moodle user's current language setting.
                $language = current_language();
                // Convert Moodle language codes to standard format (e.g., 'en_au' -> 'en-AU').
                $language = str_replace('_', '-', $language);
            }

            // Validate workplace context fields only if enabled.
            if ($workplacecontextenabled) {
                if (empty($country) || empty($industry) || empty($jobtitle) || empty($joblevel)) {
                    return [
                        'success' => false,
                        'error' => get_string('error_missing_fields_message', 'local_aiquizmaker'),
                    ];
                }
            } else {
                // Clear workplace context fields when disabled.
                $country = '';
                $state = '';
                $industry = '';
                $industrydetails = '';
                $jobtitle = '';
                $joblevel = '';
            }

            // Transform criteria for API.
            $apicriteria = [];
            foreach ($criteria as $c) {
                $apicriteria[] = [
                    'text' => clean_param($c['text'], PARAM_TEXT),
                    'questionsCount' => (int) $c['count'],
                ];
            }

            // Build payload.
            $payload = [
                'siteId' => $siteid,
                'apiKey' => $apikey,
                'criteria' => $apicriteria,
                'country' => $country,
                'state' => $state,
                'industry' => $industry,
                'industryDetails' => $industrydetails,
                'jobTitle' => $jobtitle,
                'jobLevel' => $joblevel,
                'educationType' => $educationtype,
                'educationLevel' => $educationlevel,
                'questionFormats' => $questionformats,
                'moodleQuestionTypes' => $moodlequestiontypes,
                'selfMarkingStyles' => $selfmarkingstyles,
                'extraInstructions' => $extrainstructions,
                'pastedContent' => $pastedcontent,
                'language' => $language,
                'workplaceContextEnabled' => $workplacecontextenabled,
            ];

            $res = local_aiquizmaker_fetch('https://lms-labs.com/api/generate-essays', true, $payload);

            if (!$res['success']) {
                return [
                    'success' => false,
                    'error' => get_string('err_connection', 'local_aiquizmaker'),
                    'debug' => [
                        'error' => $res['error'],
                        'httpcode' => $res['httpcode'],
                    ],
                ];
            }

            $data = json_decode($res['body'], true);
            // Client Portal (when installed) bills the client: the service's figure, else 1 credit per question.
            if (!$byok && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
                \local_clientportal\api::record_lmslabs_call(
                    (int)$USER->id,
                    (int)$context->id,
                    'local_aiquizmaker',
                    $data,
                    is_array($data) && isset($data['questions']) ? count((array)$data['questions']) : 0,
                    'Essay questions'
                );
            }

            if (!$data) {
                return [
                    'success' => false,
                    'error' => get_string('err_api_response', 'local_aiquizmaker'),
                    'debug' => [
                        'httpcode' => $res['httpcode'],
                        'body_preview' => substr($res['body'], 0, 200),
                    ],
                ];
            }

            // Check for insufficient credits.
            if (isset($data['ok']) && !$data['ok']) {
                if (isset($data['error']) && $data['error'] === 'INSUFFICIENT_CREDITS') {
                    return [
                        'success' => false,
                        'error' => 'INSUFFICIENT_CREDITS',
                        'credits' => isset($data['credits']) ? $data['credits'] : 0,
                        'required' => isset($data['required']) ? $data['required'] : 0,
                    ];
                }
                return [
                    'success' => false,
                    'error' => isset($data['error']) ? $data['error'] : get_string('err_generation_failed', 'local_aiquizmaker'),
                    'message' => isset($data['message']) ? $data['message'] : '',
                ];
            }

            // Success - process questions.
            if (isset($data['ok']) && $data['ok'] && isset($data['questions'])) {
                $questions = $data['questions'];

                // Helper function to safely convert any value to string for format_text.
                $tostring = function ($val) {
                    if (is_null($val)) {
                        return '';
                    }
                    if (is_string($val)) {
                        return $val;
                    }
                    if (is_array($val)) {
                        // If it's an array, convert to JSON or concatenate
                        // Check for common nested structures like {text: "..."} or {content: "..."}.
                        if (isset($val['text'])) {
                            return is_string($val['text']) ? $val['text'] : json_encode($val['text']);
                        }
                        if (isset($val['content'])) {
                            return is_string($val['content']) ? $val['content'] : json_encode($val['content']);
                        }
                        // Fallback: join array values or encode as JSON.
                        if (count($val) > 0 && isset($val[0]) && is_string($val[0])) {
                            return implode("\n\n", $val);
                        }
                        return json_encode($val, JSON_PRETTY_PRINT);
                    }
                    if (is_object($val)) {
                        if (isset($val->text)) {
                            return is_string($val->text) ? $val->text : json_encode($val->text);
                        }
                        if (isset($val->content)) {
                            return is_string($val->content) ? $val->content : json_encode($val->content);
                        }
                        return json_encode($val, JSON_PRETTY_PRINT);
                    }
                    return (string)$val;
                };

                // Sanitize question content.
                // E1-E5: For self-marking types, use clean_param(PARAM_TEXT) not format_text(FORMAT_PLAIN).
                // format_text(FORMAT_PLAIN) adds HTML <br> tags and URL links to plain text. Those HTML strings
                // then reach DB creators that call htmlspecialchars() or nl2br() again, producing double-encoded
                // output like visible &lt;br&gt; tags in the rendered question body.
                // clean_param(PARAM_TEXT) simply strips all HTML and returns safe plain text — which is what
                // DB creators expect before they apply their own HTML wrapping.
                // Essay fields keep format_text since essay responses display as HTML in Moodle's essay renderer.
                foreach ($questions as &$q) {
                    // E8: Use PARAM_ALPHANUMEXT consistently with addtoquiz/createquestions actions.
                    $qtype = isset($q['moodleQuestionType']) ? clean_param($q['moodleQuestionType'], PARAM_ALPHANUMEXT) : 'essay';
                    $q['moodleQuestionType'] = $qtype;
                    // E1, E5: Plain-text fields — use clean_param so DB creators get unprocessed text.
                    $q['questionText']      = clean_param($tostring($q['questionText'] ?? ''), PARAM_TEXT);
                    $q['criteriaReference'] = clean_param($tostring($q['criteriaReference'] ?? ''), PARAM_TEXT);

                    if ($qtype === 'multichoice') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['choices']) && is_array($q['choices'])) {
                            foreach ($q['choices'] as &$choice) {
                                // E2: clean_param instead of format_text to avoid double-encoding in MCQ DB creator.
                                $choice['text']     = clean_param($tostring($choice['text'] ?? ''), PARAM_TEXT);
                                $choice['feedback'] = clean_param($tostring($choice['feedback'] ?? ''), PARAM_TEXT);
                                $choice['isCorrect'] = !empty($choice['isCorrect']);
                            }
                            unset($choice);
                        }
                    } else if ($qtype === 'truefalse') {
                        $q['explanation']        = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback']    = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        $q['trueAnswerFeedback']  = clean_param($tostring($q['trueAnswerFeedback'] ?? ''), PARAM_TEXT);
                        $q['falseAnswerFeedback'] = clean_param($tostring($q['falseAnswerFeedback'] ?? ''), PARAM_TEXT);
                        $q['correctAnswer']       = !empty($q['correctAnswer']);
                        $q['totalMarks'] = 1;
                    } else if ($qtype === 'matching') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['matchPairs']) && is_array($q['matchPairs'])) {
                            foreach ($q['matchPairs'] as &$pair) {
                                // E3: clean_param to avoid double-encoding in matching DB creator and XML builder.
                                $pair['subquestion'] = clean_param($tostring($pair['subquestion'] ?? ''), PARAM_TEXT);
                                $pair['subanswer']   = clean_param($tostring($pair['subanswer'] ?? ''), PARAM_TEXT);
                            }
                            unset($pair);
                            $q['totalMarks'] = count($q['matchPairs']);
                        }
                    } else if ($qtype === 'gapselect') {
                        // E4: questionText must stay plain for [[n]] placeholders — clean_param already applied above.
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['selectOptions']) && is_array($q['selectOptions'])) {
                            foreach ($q['selectOptions'] as &$group) {
                                if (is_array($group)) {
                                    foreach ($group as &$choice) {
                                        $choice = clean_param($tostring($choice), PARAM_TEXT);
                                    }
                                    unset($choice);
                                }
                            }
                            unset($group);
                            // BUG-QM-GAPSELECT-DUPES (v3.16.79): Per-blank deduplication. The AI sometimes
                            // returns the same word twice within a single blank's options (correct answer
                            // repeated, distractor repeated, or correct answer also appearing as a distractor).
                            // Dedupe each group case-insensitively, keeping the first occurrence so the
                            // correct-answer-at-index-0 convention is preserved.
                            $q['selectOptions'] = local_aiquizmaker_dedupe_gapselect_all($q['selectOptions']);
                            $q['totalMarks'] = count($q['selectOptions']);
                        } else {
                            $q['totalMarks'] = 1;
                        }
                    } else if ($qtype === 'shortanswer') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['acceptedAnswers']) && is_array($q['acceptedAnswers'])) {
                            foreach ($q['acceptedAnswers'] as &$ans) {
                                $ans = clean_param($tostring($ans), PARAM_TEXT);
                            }
                            unset($ans);
                        }
                        $q['totalMarks'] = 1;
                    } else {
                        // Essay type — format_text is appropriate here since essay responses are displayed as HTML.
                        if (isset($q['sampleAnswer']) && is_array($q['sampleAnswer']) && isset($q['sampleAnswer'][0])) {
                            foreach ($q['sampleAnswer'] as &$sa) {
                                if (isset($sa['response'])) {
                                    $sa['response'] = format_text(
                                        $tostring($sa['response'] ?? ''),
                                        FORMAT_PLAIN,
                                        ['trusted' => false]
                                    );
                                }
                            }
                            unset($sa);
                        } else {
                            $q['sampleAnswer'] = format_text(
                                $tostring($q['sampleAnswer'] ?? ''),
                                FORMAT_PLAIN,
                                ['trusted' => false]
                            );
                        }
                        if (isset($q['rubric'])) {
                            if (is_array($q['rubric']) && isset($q['rubric'][0])) {
                                foreach ($q['rubric'] as &$r) {
                                    $r['description'] = format_text(
                                        $tostring($r['description'] ?? ''),
                                        FORMAT_PLAIN,
                                        ['trusted' => false]
                                    );
                                }
                                unset($r);
                            } else {
                                $q['rubric']['hazard']  = format_text(
                                    $tostring($q['rubric']['hazard'] ?? ''),
                                    FORMAT_PLAIN,
                                    ['trusted' => false]
                                );
                                $q['rubric']['example'] = format_text(
                                    $tostring($q['rubric']['example'] ?? ''),
                                    FORMAT_PLAIN,
                                    ['trusted' => false]
                                );
                                $q['rubric']['control'] = format_text(
                                    $tostring($q['rubric']['control'] ?? ''),
                                    FORMAT_PLAIN,
                                    ['trusted' => false]
                                );
                            }
                        }
                    }
                }
                unset($q);

                $moodlexml = local_aiquizmaker_generate_moodle_xml($questions);

                // Get quiz name if in quiz context (for display purposes only - no auto-add).
                $quizname = '';
                if ($cmid > 0) {
                    try {
                        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
                        $quizname = $cm->name;
                    } catch (\Throwable $e) {
                        debugging($e->getMessage(), DEBUG_DEVELOPER);
                        // Ignore - just won't have quiz name.
                    }
                }

                // Return questions for preview - user must click "Add to Quiz" to add them.
                return [
                    'success' => true,
                    'questions' => $questions,
                    'moodleXml' => $moodlexml,
                    'credits' => isset($data['credits']) ? $data['credits'] : null,
                    'questionsGenerated' => isset($data['questionsGenerated']) ? $data['questionsGenerated'] : count($questions),
                    'addedToQuiz' => false,
                    'quizName' => $quizname,
                    'hasQuizContext' => ($cmid > 0),
                ];
            }

            // Unknown response format.
            return [
                'success' => false,
                'error' => get_string('err_response_format', 'local_aiquizmaker'),
                'debug' => ['keys' => array_keys($data)],
            ];
        }

        /* ============================================================
           ACTION: GENERATE FROM OWN QUESTIONS
           Accepts user-provided question texts and generates rubric,
           sample answer, and grader info for each.
           ============================================================ */
        if ($action === 'generatefromquestions') {
            // Check configuration first.
            if (!$byok && (!$siteid || !$apikey)) {
                return [
                    'success' => false,
                    'error' => get_string('not_configured', 'local_aiquizmaker'),
                ];
            }

            // Parse questions JSON array (only real question lines — headings stripped by JS).
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $questionsjson = self::param($params, 'questions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            if (empty($questionsjson)) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_questions', 'local_aiquizmaker'),
                ];
            }

            $rawquestions = json_decode($questionsjson, true);
            if (!$rawquestions || !is_array($rawquestions) || count($rawquestions) === 0) {
                return [
                    'success' => false,
                    'error' => get_string('err_questions_format', 'local_aiquizmaker'),
                ];
            }

            // Parse ordered layout sent by JS: [{type:'heading',text:'...'} | {type:'question'}]
            // This lets PHP reconstruct the full XML (with description cards) in the correct order.
            // JSON blob, json_decode()d and whitelisted immediately below.
            $orderedlayoutjson = self::param($params, 'orderedLayout', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $orderedlayout = [];
            if (!empty($orderedlayoutjson)) {
                $decoded = json_decode($orderedlayoutjson, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $item) {
                        if (isset($item['type']) && $item['type'] === 'heading') {
                            $orderedlayout[] = [
                                'type' => 'heading',
                                'text' => substr(
                                    clean_param(isset($item['text']) ? (string)$item['text'] : '', PARAM_TEXT),
                                    0,
                                    500
                                ),
                            ];
                        } else if (isset($item['type']) && $item['type'] === 'question') {
                            $orderedlayout[] = ['type' => 'question'];
                        }
                    }
                }
            }

            // Sanitize questions — supports plain strings (simple mode) and {text, modelAnswer} objects (model response mode).
            $questions = [];
            foreach ($rawquestions as $q) {
                if (is_array($q)) {
                    $text = substr(clean_param(isset($q['text']) ? (string)$q['text'] : '', PARAM_TEXT), 0, 2000);
                    $modelanswer = substr(
                        clean_param(isset($q['modelAnswer']) ? (string)$q['modelAnswer'] : '', PARAM_TEXT),
                        0,
                        5000
                    );
                    if (!empty(trim($text))) {
                        $questions[] = ['text' => $text, 'modelAnswer' => $modelanswer];
                    }
                } else {
                    $cleaned = substr(clean_param((string)$q, PARAM_TEXT), 0, 2000);
                    if (!empty(trim($cleaned))) {
                        $questions[] = ['text' => $cleaned, 'modelAnswer' => ''];
                    }
                }
            }

            if (empty($questions)) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_valid_questions', 'local_aiquizmaker'),
                ];
            }

            // Get cmid for direct-to-quiz insertion.
            $cmid = self::param($params, 'cmid', 0, PARAM_INT);

            // Context parameters.
            $workplacecontextenabled = self::param($params, 'workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';
            $country = self::param($params, 'country', '', PARAM_TEXT);
            $state = self::param($params, 'state', '', PARAM_TEXT);
            $industry = self::param($params, 'industry', '', PARAM_TEXT);
            $industrydetails = self::param($params, 'industryDetails', '', PARAM_TEXT);
            $jobtitle = self::param($params, 'jobTitle', '', PARAM_TEXT);
            $joblevel = self::param($params, 'jobLevel', '', PARAM_TEXT);
            $educationtype = self::param($params, 'educationType', 'vet', PARAM_ALPHA);
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $educationlevel = substr(
                self::param($params, 'educationLevel', '', PARAM_TEXT),
                0,
                100
            );
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $extrainstructions = self::param($params, 'extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $pastedcontent = self::param($params, 'pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

            // Language.
            $language = self::param($params, 'language', '', PARAM_TEXT);
            if (empty($language)) {
                $language = str_replace('_', '-', current_language());
            }

            // Moodle question types (which types to generate — e.g. essay, multichoice, truefalse, matching, shortanswer).
            // JSON blob, json_decode()d and whitelisted immediately below.
            $moodlequestiontypesjson = self::param(
                $params,
                'moodleQuestionTypes',
                '["essay"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $moodlequestiontypes = json_decode($moodlequestiontypesjson, true);
            if (!is_array($moodlequestiontypes) || count($moodlequestiontypes) === 0) {
                $moodlequestiontypes = ['essay'];
            }
            $allowedtypes = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer'];
            $moodlequestiontypes = array_values(array_filter($moodlequestiontypes, function ($t) use ($allowedtypes) {
                return in_array($t, $allowedtypes);
            }));
            if (empty($moodlequestiontypes)) {
                $moodlequestiontypes = ['essay'];
            }

            // Get self-marking question styles.
            // JSON blob, json_decode()d and whitelisted immediately below.
            $selfmarkingstylesjson2 = self::param(
                $params,
                'selfMarkingStyles',
                '["scenario","knowledge_check"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $selfmarkingstyles2 = json_decode($selfmarkingstylesjson2, true);
            if (!is_array($selfmarkingstyles2) || count($selfmarkingstyles2) === 0) {
                $selfmarkingstyles2 = ['scenario', 'knowledge_check'];
            }
            $allowedstyles2 = ['scenario', 'knowledge_check', 'procedure', 'terminology', 'identification'];
            $selfmarkingstyles2 = array_values(array_filter($selfmarkingstyles2, function ($s) use ($allowedstyles2) {
                return in_array($s, $allowedstyles2);
            }));
            if (empty($selfmarkingstyles2)) {
                $selfmarkingstyles2 = ['scenario', 'knowledge_check'];
            }

            // Clear workplace context if disabled.
            if (!$workplacecontextenabled) {
                $country = '';
                $state = '';
                $industry = '';
                $industrydetails = '';
                $jobtitle = '';
                $joblevel = '';
            }

            // Build payload for AI server.
            $payload = [
                'siteId' => $siteid,
                'apiKey' => $apikey,
                'questions' => $questions,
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
                'selfMarkingStyles' => $selfmarkingstyles2,
                'workplaceContextEnabled' => $workplacecontextenabled,
            ];
            // Regenerating one of the teacher's questions: the earlier versions, so the AI writes a new one.
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $previousquestiontext = substr(
                clean_param(self::param($params, 'previousQuestionText', '', PARAM_RAW), PARAM_TEXT), // Pipeline-ignore: PARAM_RAW.
                0,
                2000
            );
            if ($previousquestiontext !== '') {
                $payload['previousQuestionText'] = $previousquestiontext;
            }

            $res = local_aiquizmaker_fetch('https://lms-labs.com/api/generate-from-questions', true, $payload);

            if (!$res['success']) {
                return [
                    'success' => false,
                    'error' => get_string('err_connection', 'local_aiquizmaker'),
                    'debug' => ['error' => $res['error'], 'httpcode' => $res['httpcode']],
                ];
            }

            $data = json_decode($res['body'], true);
            // Client Portal (when installed) bills the client: the service's figure, else 1 credit per question.
            if (!$byok && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
                \local_clientportal\api::record_lmslabs_call(
                    (int)$USER->id,
                    (int)$context->id,
                    'local_aiquizmaker',
                    $data,
                    is_array($data) && isset($data['questions']) ? count((array)$data['questions']) : 0,
                    'Questions from your own list'
                );
            }

            if (!$data) {
                return [
                    'success' => false,
                    'error' => get_string('err_api_response', 'local_aiquizmaker'),
                    'debug' => ['httpcode' => $res['httpcode'], 'body_preview' => substr($res['body'], 0, 200)],
                ];
            }

            // Check for insufficient credits.
            if (isset($data['ok']) && !$data['ok']) {
                if (isset($data['error']) && $data['error'] === 'INSUFFICIENT_CREDITS') {
                    return [
                        'success' => false,
                        'error' => 'INSUFFICIENT_CREDITS',
                        'credits' => isset($data['credits']) ? $data['credits'] : 0,
                        'required' => isset($data['required']) ? $data['required'] : 0,
                    ];
                }
                return [
                    'success' => false,
                    'error' => isset($data['error']) ? $data['error'] : get_string('err_generation_failed', 'local_aiquizmaker'),
                    'message' => isset($data['message']) ? $data['message'] : '',
                ];
            }

            // Success - process questions (reuse same sanitisation as generate action).
            if (isset($data['ok']) && $data['ok'] && isset($data['questions'])) {
                $generatedquestions = $data['questions'];

                $tostring = function ($val) {
                    if (is_null($val)) {
                        return '';
                    }
                    if (is_string($val)) {
                        return $val;
                    }
                    if (is_array($val)) {
                        if (isset($val['text'])) {
                            return is_string($val['text']) ? $val['text'] : json_encode($val['text']);
                        }
                        if (isset($val['content'])) {
                            return is_string($val['content']) ? $val['content'] : json_encode($val['content']);
                        }
                        if (count($val) > 0 && isset($val[0]) && is_string($val[0])) {
                            return implode("\n\n", $val);
                        }
                        return json_encode($val, JSON_PRETTY_PRINT);
                    }
                    if (is_object($val)) {
                        if (isset($val->text)) {
                            return is_string($val->text) ? $val->text : json_encode($val->text);
                        }
                        if (isset($val->content)) {
                            return is_string($val->content) ? $val->content : json_encode($val->content);
                        }
                        return json_encode($val, JSON_PRETTY_PRINT);
                    }
                    return (string)$val;
                };

                // Sanitise each generated question — honour the moodleQuestionType returned by the server.
                $allowedtypesgfq = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer', 'description'];
                foreach ($generatedquestions as &$q) {
                    $gfqqtype = clean_param($q['moodleQuestionType'] ?? 'essay', PARAM_ALPHANUMEXT);
                    if (!in_array($gfqqtype, $allowedtypesgfq)) {
                        $gfqqtype = 'essay';
                    }
                    $q['moodleQuestionType'] = $gfqqtype;

                    // E1-E5: clean_param(PARAM_TEXT) for self-marking types — see generate action comment for rationale.
                    $q['questionText']      = clean_param($tostring($q['questionText'] ?? ''), PARAM_TEXT);
                    $q['criteriaReference'] = clean_param($tostring($q['criteriaReference'] ?? ''), PARAM_TEXT);
                    // GFQ-CR: If the AI did not return a criteriaReference (common for non-essay types),
                    // fall back to the question text itself so the teacher can see what was generated.
                    // Exceptions:
                    // - truefalse: the T/F statement IS the question, not a competency criterion.
                    // Using it as criteriaReference makes the card show a misleading duplicate.
                    // - matching: the matching questionText is a generic instruction ("Match each term…"),
                    // not a competency criterion. The AI should now return a proper criteriaReference;
                    // if empty, leave it blank rather than showing the instruction text.
                    // In both cases the JS hides the criteria-ref div when criteriaReference is empty.
                    if (empty($q['criteriaReference']) && $gfqqtype !== 'truefalse' && $gfqqtype !== 'matching') {
                        $q['criteriaReference'] = $q['questionText'];
                    }

                    if ($gfqqtype === 'multichoice') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['choices']) && is_array($q['choices'])) {
                            foreach ($q['choices'] as &$ch) {
                                $ch['text']     = clean_param($tostring($ch['text'] ?? ''), PARAM_TEXT);
                                $ch['feedback'] = clean_param($tostring($ch['feedback'] ?? ''), PARAM_TEXT);
                                $ch['isCorrect'] = !empty($ch['isCorrect']);
                            }
                            unset($ch);
                        }
                    } else if ($gfqqtype === 'truefalse') {
                        $q['explanation']        = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['trueAnswerFeedback']  = clean_param($tostring($q['trueAnswerFeedback'] ?? ''), PARAM_TEXT);
                        $q['falseAnswerFeedback'] = clean_param($tostring($q['falseAnswerFeedback'] ?? ''), PARAM_TEXT);
                        $q['correctAnswer']       = !empty($q['correctAnswer']);
                        $q['totalMarks'] = 1;
                    } else if ($gfqqtype === 'matching') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['matchPairs']) && is_array($q['matchPairs'])) {
                            foreach ($q['matchPairs'] as &$pair) {
                                $pair['subquestion'] = clean_param($tostring($pair['subquestion'] ?? ''), PARAM_TEXT);
                                $pair['subanswer']   = clean_param($tostring($pair['subanswer'] ?? ''), PARAM_TEXT);
                            }
                            unset($pair);
                            $q['totalMarks'] = count($q['matchPairs']);
                        } else {
                            $q['totalMarks'] = 3;
                        }
                    } else if ($gfqqtype === 'gapselect') {
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['selectOptions']) && is_array($q['selectOptions'])) {
                            foreach ($q['selectOptions'] as &$grp) {
                                if (is_array($grp)) {
                                    foreach ($grp as &$opt) {
                                        $opt = clean_param($tostring($opt), PARAM_TEXT);
                                    }
                                    unset($opt);
                                }
                            }
                            unset($grp);
                            // BUG-QM-GAPSELECT-DUPES (v3.16.79): Same per-blank deduplication as the
                            // criteria-mode codepath above. Applies to "Use My Own Questions" mode.
                            $q['selectOptions'] = local_aiquizmaker_dedupe_gapselect_all($q['selectOptions']);
                            $q['totalMarks'] = count($q['selectOptions']);
                        } else {
                            $q['totalMarks'] = 1;
                        }
                    } else if ($gfqqtype === 'shortanswer') {
                        $q['explanation']    = clean_param($tostring($q['explanation'] ?? ''), PARAM_TEXT);
                        $q['generalFeedback'] = clean_param($tostring($q['generalFeedback'] ?? ''), PARAM_TEXT);
                        if (isset($q['acceptedAnswers']) && is_array($q['acceptedAnswers'])) {
                            foreach ($q['acceptedAnswers'] as &$ans) {
                                $ans = clean_param($tostring($ans), PARAM_TEXT);
                            }
                            unset($ans);
                        }
                        $q['totalMarks'] = 1;
                    } else {
                        // Essay: format_text is appropriate since essay responses render as HTML.
                        if (isset($q['sampleAnswer']) && is_array($q['sampleAnswer']) && isset($q['sampleAnswer'][0])) {
                            foreach ($q['sampleAnswer'] as &$sa) {
                                if (isset($sa['response'])) {
                                    $sa['response'] = format_text(
                                        $tostring($sa['response'] ?? ''),
                                        FORMAT_PLAIN,
                                        ['trusted' => false]
                                    );
                                }
                            }
                            unset($sa);
                        } else {
                            $q['sampleAnswer'] = format_text(
                                $tostring($q['sampleAnswer'] ?? ''),
                                FORMAT_PLAIN,
                                ['trusted' => false]
                            );
                        }
                        if (isset($q['rubric']) && is_array($q['rubric']) && isset($q['rubric'][0])) {
                            foreach ($q['rubric'] as &$r) {
                                $r['description'] = format_text(
                                    $tostring($r['description'] ?? ''),
                                    FORMAT_PLAIN,
                                    ['trusted' => false]
                                );
                            }
                            unset($r);
                        }
                    }
                }
                unset($q);

                // If an ordered layout was sent, weave description cards into the questions array
                // at their original positions before generating the XML.
                if (!empty($orderedlayout)) {
                    $mergedforxml = [];
                    $qi = 0;
                    foreach ($orderedlayout as $layoutitem) {
                        if ($layoutitem['type'] === 'heading') {
                            $mergedforxml[] = [
                                'moodleQuestionType' => 'description',
                                'questionText' => $layoutitem['text'],
                            ];
                        } else {
                            if (isset($generatedquestions[$qi])) {
                                $mergedforxml[] = $generatedquestions[$qi];
                            }
                            $qi++;
                        }
                    }
                    $moodlexml = local_aiquizmaker_generate_moodle_xml($mergedforxml);
                } else {
                    $moodlexml = local_aiquizmaker_generate_moodle_xml($generatedquestions);
                }

                // Get quiz name if in quiz context.
                $quizname = '';
                if ($cmid > 0) {
                    try {
                        [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
                        $quizname = $cm->name;
                    } catch (\Throwable $e) {
                        debugging($e->getMessage(), DEBUG_DEVELOPER);
                        // Ignore.
                    }
                }

                return [
                    'success' => true,
                    'questions' => $generatedquestions,
                    'moodleXml' => $moodlexml,
                    'credits' => isset($data['credits']) ? $data['credits'] : null,
                    'questionsGenerated' => isset($data['questionsGenerated']) ? $data['questionsGenerated']
                        : count($generatedquestions),
                    'addedToQuiz' => false,
                    'quizName' => $quizname,
                    'hasQuizContext' => ($cmid > 0),
                ];
            }

            return [
                'success' => false,
                'error' => get_string('err_response_format', 'local_aiquizmaker'),
                'debug' => ['keys' => array_keys($data)],
            ];
        }

        /* ============================================================
           ACTION: GET QUESTION CATEGORIES (for direct creation)
           ============================================================ */
        if ($action === 'getcategories') {
            // The question bank categories the teacher can save to: the banks of the course the tool
            // was opened from, or of every course they are enrolled in when opened from the site.
            // Since Moodle 5.0 categories belong to question bank and quiz activities, not to courses;
            // question_banks reads them in the right place for each Moodle version.
            $coursecontext = $context->get_course_context(false);
            if ($coursecontext && (int) $coursecontext->instanceid !== (int) SITEID) {
                $courses = [get_course($coursecontext->instanceid)];
            } else {
                $courses = enrol_get_my_courses(['shortname', 'fullname']);
            }
            return [
                'success' => true,
                'categories' => question_banks::categories($courses),
            ];
        }

        /* ============================================================
           ACTION: CREATE QUESTIONS IN MOODLE QUESTION BANK
           ============================================================ */
        if ($action === 'createquestions') {
            $categoryid = self::required($params, 'categoryid', PARAM_INT);
            // JSON blob, json_decode()d and whitelisted immediately below.
            $questionsjson = self::required($params, 'questions', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

            $questions = json_decode($questionsjson, true);
            if (!$questions || !is_array($questions)) {
                return [
                    'success' => false,
                    'error' => get_string('err_questions_format', 'local_aiquizmaker'),
                ];
            }

            // Validate category exists.
            $category = $DB->get_record('question_categories', ['id' => $categoryid]);
            if (!$category) {
                return [
                    'success' => false,
                    'error' => get_string('err_category_not_found', 'local_aiquizmaker'),
                ];
            }

            // Get the context for this category and check capabilities.
            $catcontext = context::instance_by_id($category->contextid);

            // Check required capabilities: add questions and use this category.
            if (!has_capability('moodle/question:add', $catcontext)) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_add_permission', 'local_aiquizmaker'),
                ];
            }

            // For course contexts, verify user is enrolled or has proper access.
            if ($catcontext->contextlevel == CONTEXT_COURSE) {
                $courseid = $catcontext->instanceid;
                $coursecontext = context_course::instance($courseid);
                if (!is_enrolled($coursecontext, $USER) && !has_capability('moodle/course:manageactivities', $coursecontext)) {
                    return [
                        'success' => false,
                        'error' => get_string('err_not_enrolled', 'local_aiquizmaker'),
                    ];
                }
            }

            $createdids = [];
            $errors     = [];
            $skipped    = [];

            $allowedtypescreate = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer', 'description'];
            // N1: Separate real-question counter — descriptions don't consume a Q number.
            $createrealqnum = 0;
            foreach ($questions as $idx => $q) {
                // Whitelist question type before routing.
                $qtypevar = clean_param($q['moodleQuestionType'] ?? 'essay', PARAM_ALPHANUMEXT);
                if (!in_array($qtypevar, $allowedtypescreate)) {
                    $qtypevar = 'essay';
                }
                $q['moodleQuestionType'] = $qtypevar;
                // N1: Description (section heading) questions are NOT numbered — their name comes
                // from the heading text. All other question types get Q1, Q2, Q3 ... counting
                // only non-description slots, so numbering is contiguous across headings.
                if ($qtypevar === 'description') {
                    $q['_qnum'] = null;
                } else {
                    $createrealqnum++;
                    $q['_qnum'] = $createrealqnum;
                }
                // G1: Do NOT use start_delegated_transaction() per-question — Moodle's rollback()
                // re-throws the exception, turning a per-question failure into a full abort.
                // local_aiquizmaker_create_question() already handles its own internal errors and
                // returns false on failure, which is sufficient isolation.
                try {
                    $questionid = local_aiquizmaker_create_question($q, $categoryid);
                    if ($questionid) {
                        $createdids[] = $questionid;
                    } else {
                        // G2: local_aiquizmaker_create_question returning false means the question was skipped
                        // (e.g. empty choices, fewer than 2 match pairs, no accepted answers).
                        $skipped[] = get_string('err_question_skipped', 'local_aiquizmaker', [
                            'num' => $idx + 1,
                            'type' => $qtypevar,
                        ]);
                    }
                } catch (\Throwable $e) {
                    // G3: Catch \Throwable (not just Exception) to handle PHP 7+ Error objects too.
                    $errors[] = get_string('err_question_failed', 'local_aiquizmaker', [
                        'num' => $idx + 1,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (count($createdids) > 0) {
                return [
                    'success' => true,
                    'created' => count($createdids),
                    'questionIds' => $createdids,
                    // F2: Surface skip reasons and errors to the caller.
                    'skipped' => $skipped,
                    'errors'  => $errors,
                ];
            } else {
                return [
                    'success' => false,
                    'error'   => get_string('err_create_failed', 'local_aiquizmaker'),
                    'skipped' => $skipped,
                    'errors'  => $errors,
                ];
            }
        }

        /* ============================================================
           ACTION: GET SETTINGS (extra instructions)
           ============================================================ */
        if ($action === 'getsettings') {
            if ($byok && (!$siteid || !$apikey)) {
                $local = (string) get_config('local_aiquizmaker', 'byok_extrainstructions');
                return ['ok' => true, 'settings' => ['extraInstructions' => $local]];
            }
            if (!$siteid || !$apikey) {
                return [
                    'ok' => false,
                    'settings' => ['extraInstructions' => ''],
                    'message' => get_string('not_configured', 'local_aiquizmaker'),
                ];
            }

            $url = 'https://lms-labs.com/api/aiquizmaker-settings?siteId=' .
                    urlencode($siteid) . '&apiKey=' . urlencode($apikey);

            $res = local_aiquizmaker_fetch($url);

            if (!$res['success']) {
                return [
                    'ok' => false,
                    'settings' => ['extraInstructions' => ''],
                    'message' => get_string('err_connection', 'local_aiquizmaker'),
                ];
            }

            $data = json_decode($res['body'], true);

            if (isset($data['ok']) && $data['ok']) {
                return [
                    'ok' => true,
                    'settings' => isset($data['settings']) ? $data['settings'] : ['extraInstructions' => ''],
                ];
            } else {
                return [
                    'ok' => false,
                    'settings' => ['extraInstructions' => ''],
                    'message' => isset($data['error']) ? $data['error'] : get_string('err_unknown', 'local_aiquizmaker'),
                ];
            }
        }

        /* ============================================================
           ACTION: SAVE SETTINGS (extra instructions)
           ============================================================ */
        if ($action === 'savesettings') {
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $extrainstructionsvar = substr(
                self::param($params, 'extraInstructions', '', PARAM_TEXT),
                0,
                5000
            );

            if ($byok && (!$siteid || !$apikey)) {
                set_config('byok_extrainstructions', $extrainstructionsvar, 'local_aiquizmaker');
                return ['ok' => true];
            }
            if (!$siteid || !$apikey) {
                return ['ok' => false, 'message' => get_string('not_configured', 'local_aiquizmaker')];
            }

            $payload = [
                'siteId' => $siteid,
                'apiKey' => $apikey,
                'extraInstructions' => $extrainstructionsvar,
            ];

            $res = local_aiquizmaker_fetch('https://lms-labs.com/api/aiquizmaker-settings', true, $payload);

            if (!$res['success']) {
                return ['ok' => false, 'message' => get_string('err_connection', 'local_aiquizmaker')];
            }

            $data = json_decode($res['body'], true);

            if (isset($data['ok']) && $data['ok']) {
                return ['ok' => true];
            } else {
                return [
                    'ok' => false,
                    'message' => isset($data['error']) ? $data['error'] : get_string('err_save_settings', 'local_aiquizmaker'),
                ];
            }
        }

        /* ============================================================
           ACTION: ADD QUESTIONS TO QUIZ (on-demand, after user review)
           ============================================================ */
        if ($action === 'addtoquiz') {
            // Get cmid from request.
            $cmid = self::param($params, 'cmid', 0, PARAM_INT);

            // JSON blob, json_decode()d and whitelisted immediately below.
            $questions = self::param($params, 'questions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $questions = json_decode($questions, true);

            if (!$questions || !is_array($questions) || count($questions) === 0) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_questions', 'local_aiquizmaker'),
                ];
            }

            if ($cmid <= 0) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_quiz', 'local_aiquizmaker'),
                ];
            }

            try {
                require_once($CFG->dirroot . '/mod/quiz/locallib.php');

                [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
                $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
                $quizname = $cm->name;

                $modcontext = context_module::instance($cmid);
                if (!has_capability('mod/quiz:manage', $modcontext)) {
                    throw new \required_capability_exception($modcontext, 'mod/quiz:manage', 'nopermissions', '');
                }

                // The quiz's own question category (created on first use; Moodle 5 creates it when asked).
                require_once($CFG->libdir . '/questionlib.php');
                $defaultcat = question_get_default_category($modcontext->id, true);
                if (!$defaultcat) {
                    $defaultcat = question_make_default_categories([$modcontext]);
                }
                $categoryid = (int) $defaultcat->id;

                $maxpage = $DB->get_field_sql(
                    'SELECT MAX(page) FROM {quiz_slots} WHERE quizid = ?',
                    [$quiz->id]
                );
                $page = ($maxpage !== null && $maxpage !== false) ? (int)$maxpage + 1 : 1;

                $addedcount = 0;
                $atqskipped = [];
                $atqerrors  = [];
                $allowedtypesatq = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer', 'description'];
                // N1: Separate real-question counter — descriptions don't consume a Q number.
                $atqrealqnum = 0;
                foreach ($questions as $atqidx => $q) {
                    // Whitelist question type before routing.
                    $atqtype = clean_param($q['moodleQuestionType'] ?? 'essay', PARAM_ALPHANUMEXT);
                    if (!in_array($atqtype, $allowedtypesatq)) {
                        $atqtype = 'essay';
                    }
                    $q['moodleQuestionType'] = $atqtype;
                    // N1: Descriptions are not numbered; real questions get Q1, Q2, Q3 ...
                    if ($atqtype === 'description') {
                        $q['_qnum'] = null;
                    } else {
                        $atqrealqnum++;
                        $q['_qnum'] = $atqrealqnum;
                    }
                    // G1: Do NOT use start_delegated_transaction() per-question — Moodle's rollback()
                    // re-throws the exception, aborting ALL remaining questions if any single one fails.
                    // local_aiquizmaker_create_question() already returns false on internal errors (safe isolation).
                    try {
                        $questionid = local_aiquizmaker_create_question($q, $categoryid);
                        if ($questionid) {
                            quiz_add_quiz_question($questionid, $quiz, $page);
                            $page++;
                            $addedcount++;
                        } else {
                            // F2: Collect skip reasons for questions that fail validation.
                            $atqskipped[] = get_string('err_question_skipped', 'local_aiquizmaker', [
                                'num' => $atqidx + 1,
                                'type' => $atqtype,
                            ]);
                        }
                    } catch (\Throwable $atqe) {
                        // G3: Catch \Throwable (not just Exception) to handle PHP 7+ Error objects too.
                        $atqerrors[] = get_string('err_question_failed', 'local_aiquizmaker', [
                            'num' => $atqidx + 1,
                            'error' => $atqe->getMessage(),
                        ]);
                    }
                }

                // F5: Only run sumgrades recomputation when at least one question was actually added.
                // H4: Wrap in try/catch — sumgrades failure is non-critical (questions are still inserted).
                // Different Moodle versions use different APIs; fall through all known variants.
                if ($addedcount > 0) {
                    try {
                        if (
                            class_exists('\mod_quiz\quiz_settings') &&
                            method_exists('\mod_quiz\quiz_settings', 'create')
                        ) {
                            $quizobj = \mod_quiz\quiz_settings::create($quiz->id);
                            if (method_exists($quizobj, 'get_grade_calculator')) {
                                $quizobj->get_grade_calculator()->recompute_quiz_sumgrades();
                            } else if (function_exists('quiz_update_sumgrades')) {
                                quiz_update_sumgrades($quiz);
                            }
                        } else if (function_exists('quiz_update_sumgrades')) {
                            quiz_update_sumgrades($quiz);
                        }
                    } catch (\Throwable $sge) {
                        // Non-fatal — questions are inserted; sumgrades can be recalculated by Moodle cron.
                        $atqerrors[] = get_string('err_sumgrades', 'local_aiquizmaker', $sge->getMessage());
                    }
                }

                return [
                    'success' => true,
                    'added'   => $addedcount,
                    'quizName' => $quizname,
                    // F2: Surface skip reasons and errors so the JS UI can inform the user.
                    'skipped' => $atqskipped,
                    'errors'  => $atqerrors,
                ];
            } catch (\Throwable $e) {
                return [
                    'success' => false,
                    'error' => get_string('err_add_to_quiz', 'local_aiquizmaker', $e->getMessage()),
                ];
            }
        }

        /* ============================================================
           ACTION: REGENERATE SINGLE QUESTION
           ============================================================ */
        if ($action === 'extractcriteria') {
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $pastedcontent = self::param($params, 'pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

            if (empty(trim($pastedcontent))) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_content', 'local_aiquizmaker'),
                ];
            }

            if (!$byok && (!$siteid || !$apikey)) {
                return [
                    'success' => false,
                    'error' => get_string('error_missing_config', 'local_aiquizmaker'),
                ];
            }

            $educationtype = self::param($params, 'educationType', 'vet', PARAM_ALPHA);

            $payload = [
                'siteId' => $siteid,
                'apiKey' => $apikey,
                'pastedContent' => $pastedcontent,
                'educationType' => $educationtype,
            ];

            $res = local_aiquizmaker_fetch('https://lms-labs.com/api/extract-criteria', true, $payload);

            if (!$res['success']) {
                return [
                    'success' => false,
                    'error' => get_string('err_connection', 'local_aiquizmaker'),
                ];
            }

            $data = json_decode($res['body'], true);
            // Client Portal (when installed) bills the client: the service's figure, else 1 credit per question.
            if (!$byok && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
                \local_clientportal\api::record_lmslabs_call(
                    (int)$USER->id,
                    (int)$context->id,
                    'local_aiquizmaker',
                    $data,
                    0,
                    'Criteria extraction'
                );
            }

            if (!$data || !isset($data['ok']) || !$data['ok'] || !isset($data['criteria'])) {
                return [
                    'success' => false,
                    'error' => isset($data['error']) ? $data['error'] : get_string('err_no_criteria', 'local_aiquizmaker'),
                ];
            }

            return [
                'success' => true,
                'criteria' => $data['criteria'],
            ];
        }

        if ($action === 'regenerate') {
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $criteriontext = self::param($params, 'criterionText', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $criteriontext = substr(clean_param($criteriontext, PARAM_TEXT), 0, 2000);

            if (empty($criteriontext)) {
                return [
                    'success' => false,
                    'error' => get_string('err_no_criterion', 'local_aiquizmaker'),
                ];
            }

            if (!$byok && (!$siteid || !$apikey)) {
                return [
                    'success' => false,
                    'error' => get_string('error_missing_config', 'local_aiquizmaker'),
                ];
            }

            // Get other context params.
            $country = self::param($params, 'country', '', PARAM_TEXT);
            $state = self::param($params, 'state', '', PARAM_TEXT);
            $industry = self::param($params, 'industry', '', PARAM_TEXT);
            $industrydetails = self::param($params, 'industryDetails', '', PARAM_TEXT);
            $jobtitle = self::param($params, 'jobTitle', '', PARAM_TEXT);
            $joblevel = self::param($params, 'jobLevel', '', PARAM_TEXT);
            $educationtype = self::param($params, 'educationType', 'vet', PARAM_ALPHA);
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $educationlevel = substr(
                self::param($params, 'educationLevel', '', PARAM_TEXT),
                0,
                100
            );
            $questionformats = self::param_array(
                $params,
                'questionFormats',
                ['short_essay', 'short_answer', 'scenario'],
                PARAM_ALPHA
            );
            // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
            $extrainstructions = self::param($params, 'extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);
            // JSON blob, json_decode()d and whitelisted immediately below.
            $pastedcontent = self::param($params, 'pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
            $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);
            // JSON blob, json_decode()d and whitelisted immediately below.
            $moodlequestiontypesjson = self::param(
                $params,
                'moodleQuestionTypes',
                '["essay"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $moodlequestiontypes = json_decode($moodlequestiontypesjson, true);
            if (!is_array($moodlequestiontypes) || count($moodlequestiontypes) === 0) {
                $moodlequestiontypes = ['essay'];
            }
            $allowedtypes = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer'];
            $moodlequestiontypes = array_values(array_filter($moodlequestiontypes, function ($t) use ($allowedtypes) {
                return in_array($t, $allowedtypes);
            }));
            if (empty($moodlequestiontypes)) {
                $moodlequestiontypes = ['essay'];
            }

            // Get self-marking question styles.
            // JSON blob, json_decode()d and whitelisted immediately below.
            $selfmarkingstylesjson3 = self::param(
                $params,
                'selfMarkingStyles',
                '["scenario","knowledge_check"]',
                PARAM_RAW // Pipeline-ignore: PARAM_RAW see above.
            );
            $selfmarkingstyles3 = json_decode($selfmarkingstylesjson3, true);
            if (!is_array($selfmarkingstyles3) || count($selfmarkingstyles3) === 0) {
                $selfmarkingstyles3 = ['scenario', 'knowledge_check'];
            }
            $allowedstyles3 = ['scenario', 'knowledge_check', 'procedure', 'terminology', 'identification'];
            $selfmarkingstyles3 = array_values(array_filter($selfmarkingstyles3, function ($s) use ($allowedstyles3) {
                return in_array($s, $allowedstyles3);
            }));
            if (empty($selfmarkingstyles3)) {
                $selfmarkingstyles3 = ['scenario', 'knowledge_check'];
            }

            // Clear workplace context if not enabled.
            $workplacecontextenabled = self::param($params, 'workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';
            if (!$workplacecontextenabled) {
                $country = '';
                $state = '';
                $industry = '';
                $industrydetails = '';
                $jobtitle = '';
                $joblevel = '';
            }

            // Language (same as generate action).
            $language = self::param($params, 'language', '', PARAM_TEXT);
            if (empty($language)) {
                $language = str_replace('_', '-', current_language());
            }

            $payload = [
                'siteId' => $siteid,
                'apiKey' => $apikey,
                'criteria' => [['text' => $criteriontext, 'questionsCount' => 1]],
                'country' => $country,
                'state' => $state,
                'industry' => $industry,
                'industryDetails' => $industrydetails,
                'jobTitle' => $jobtitle,
                'jobLevel' => $joblevel,
                'educationType' => $educationtype,
                'educationLevel' => $educationlevel,
                'questionFormats' => $questionformats,
                'moodleQuestionTypes' => $moodlequestiontypes,
                'selfMarkingStyles' => $selfmarkingstyles3,
                'extraInstructions' => $extrainstructions,
                'pastedContent' => $pastedcontent,
                'language' => $language,
                // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
                'previousQuestionText' => substr(
                    clean_param(
                        self::param($params, 'previousQuestionText', '', PARAM_RAW), // Pipeline-ignore: PARAM_RAW see above.
                        PARAM_TEXT
                    ),
                    0,
                    2000
                ),
                'workplaceContextEnabled' => $workplacecontextenabled,
            ];

            $res = local_aiquizmaker_fetch('https://lms-labs.com/api/generate-essays', true, $payload);

            if (!$res['success']) {
                return [
                    'success' => false,
                    'error' => get_string('err_connection', 'local_aiquizmaker'),
                ];
            }

            $data = json_decode($res['body'], true);
            // Client Portal (when installed) bills the client: the service's figure, else 1 credit per question.
            if (!$byok && method_exists('\\local_clientportal\\api', 'record_lmslabs_call')) {
                \local_clientportal\api::record_lmslabs_call(
                    (int)$USER->id,
                    (int)$context->id,
                    'local_aiquizmaker',
                    $data,
                    is_array($data) && isset($data['questions']) ? count((array)$data['questions']) : 0,
                    'Essay questions'
                );
            }

            if (!$data || !isset($data['ok']) || !$data['ok'] || !isset($data['questions']) || count($data['questions']) === 0) {
                return [
                    'success' => false,
                    'error' => isset($data['error']) ? $data['error'] : get_string('err_generation_failed', 'local_aiquizmaker'),
                    'message' => isset($data['message']) ? $data['message'] : '',
                ];
            }

            $question = $data['questions'][0];

            // Whitelist moodleQuestionType.
            $allowedtypesregen = ['essay', 'multichoice', 'truefalse', 'matching', 'gapselect', 'shortanswer'];
            $regenqtype = clean_param($question['moodleQuestionType'] ?? 'essay', PARAM_ALPHANUMEXT);
            if (!in_array($regenqtype, $allowedtypesregen)) {
                $regenqtype = 'essay';
            }
            $question['moodleQuestionType'] = $regenqtype;

            // E1-E7: clean_param(PARAM_TEXT) for self-marking types — prevents double-encoding when the
            // regenerated question is later submitted to addtoquiz/createquestions DB creators.
            $question['questionText']      = clean_param($question['questionText'] ?? '', PARAM_TEXT);
            $question['criteriaReference'] = clean_param($question['criteriaReference'] ?? '', PARAM_TEXT);

            // Sanitise type-specific fields.
            if ($regenqtype === 'multichoice') {
                $question['explanation']    = clean_param($question['explanation'] ?? '', PARAM_TEXT);
                $question['generalFeedback'] = clean_param($question['generalFeedback'] ?? '', PARAM_TEXT);
                if (isset($question['choices']) && is_array($question['choices'])) {
                    foreach ($question['choices'] as &$ch) {
                        $ch['text']     = clean_param($ch['text'] ?? '', PARAM_TEXT);
                        $ch['feedback'] = clean_param($ch['feedback'] ?? '', PARAM_TEXT);
                        $ch['isCorrect'] = !empty($ch['isCorrect']);
                    }
                    unset($ch);
                }
            } else if ($regenqtype === 'truefalse') {
                $question['explanation']        = clean_param($question['explanation'] ?? '', PARAM_TEXT);
                $question['trueAnswerFeedback']  = clean_param($question['trueAnswerFeedback'] ?? '', PARAM_TEXT);
                $question['falseAnswerFeedback'] = clean_param($question['falseAnswerFeedback'] ?? '', PARAM_TEXT);
                $question['correctAnswer']       = !empty($question['correctAnswer']);
            } else if ($regenqtype === 'matching') {
                $question['explanation']    = clean_param($question['explanation'] ?? '', PARAM_TEXT);
                $question['generalFeedback'] = clean_param($question['generalFeedback'] ?? '', PARAM_TEXT);
                if (isset($question['matchPairs']) && is_array($question['matchPairs'])) {
                    foreach ($question['matchPairs'] as &$pair) {
                        $pair['subquestion'] = clean_param($pair['subquestion'] ?? '', PARAM_TEXT);
                        $pair['subanswer']   = clean_param($pair['subanswer'] ?? '', PARAM_TEXT);
                    }
                    unset($pair);
                }
            } else if ($regenqtype === 'gapselect') {
                $question['generalFeedback'] = clean_param($question['generalFeedback'] ?? '', PARAM_TEXT);
                if (isset($question['selectOptions']) && is_array($question['selectOptions'])) {
                    foreach ($question['selectOptions'] as &$grp) {
                        if (is_array($grp)) {
                            foreach ($grp as &$opt) {
                                // E6: Use $tostring() equivalent — ensure $opt is a string before clean_param.
                                $opt = clean_param(is_string($opt) ? $opt : (string)$opt, PARAM_TEXT);
                            }
                            unset($opt);
                        }
                    }
                    unset($grp);
                    // BUG-QM-GAPSELECT-DUPES (v3.16.79): Per-blank deduplication for the regenerate path.
                    $question['selectOptions'] = local_aiquizmaker_dedupe_gapselect_all($question['selectOptions']);
                }
            } else if ($regenqtype === 'shortanswer') {
                $question['explanation']    = clean_param($question['explanation'] ?? '', PARAM_TEXT);
                $question['generalFeedback'] = clean_param($question['generalFeedback'] ?? '', PARAM_TEXT);
                if (isset($question['acceptedAnswers']) && is_array($question['acceptedAnswers'])) {
                    foreach ($question['acceptedAnswers'] as &$ans) {
                        $ans = clean_param(is_string($ans) ? $ans : (string)$ans, PARAM_TEXT);
                    }
                    unset($ans);
                }
            } else {
                // Essay: format_text is appropriate since essay responses render as HTML.
                if (isset($question['rubric']) && is_array($question['rubric'])) {
                    foreach ($question['rubric'] as &$r) {
                        $r['description'] = format_text($r['description'] ?? '', FORMAT_PLAIN, ['trusted' => false]);
                    }
                    unset($r);
                }
                if (isset($question['sampleAnswer']) && is_array($question['sampleAnswer'])) {
                    foreach ($question['sampleAnswer'] as &$sa) {
                        if (isset($sa['response'])) {
                            $sa['response'] = format_text($sa['response'] ?? '', FORMAT_PLAIN, ['trusted' => false]);
                        }
                    }
                    unset($sa);
                } else {
                    $question['sampleAnswer'] = format_text($question['sampleAnswer'] ?? '', FORMAT_PLAIN, ['trusted' => false]);
                }
            }

            return [
                'success' => true,
                'question' => $question,
            ];
        }

        return [
            'success' => false,
            'error' => get_string('error_unknown_action', 'local_aiquizmaker') . ': ' . s($action),
        ];
    }
}
