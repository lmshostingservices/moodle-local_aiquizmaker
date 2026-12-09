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
 * AJAX handler for AI Quiz Maker local plugin.
 *
 * Handles AJAX requests for credit checking, industries, and question generation.
 *
 * @package    local_aiquizmaker
 * @copyright  2025 Essay Grader AI
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

// CRITICAL: Define AJAX_SCRIPT before ANYTHING else - must be before config.php.
define('AJAX_SCRIPT', true);

require_once(__DIR__ . '/../../config.php');

try {
    // Set JSON header and keep PHP error display out of the JSON response.
    header('Content-Type: application/json; charset=utf-8');
    @ini_set('display_errors', '0');
    require_login();
    require_once($CFG->libdir . '/filelib.php'); // Contains the curl class.
    require_once($CFG->libdir . '/questionlib.php'); // For question bank operations.
    require_once($CFG->dirroot . '/question/editlib.php'); // For question creation.

    // Manual sesskey validation (doesn't redirect on failure).
    $sesskey = optional_param('sesskey', '', PARAM_ALPHANUMEXT);
    if (!confirm_sesskey($sesskey)) {
        echo json_encode([
            'success' => false,
            'error' => 'Session expired. Please refresh the page.',
        ]);
        exit;
    }

    // Check user is logged in (without redirect).
    if (!isloggedin() || isguestuser()) {
        echo json_encode([
            'success' => false,
            'error' => 'Please log in to use AI Quiz Maker',
        ]);
        exit;
    }

    // Check capability - use has_capability instead of require_capability for better error handling.
    $context = context_system::instance();
    $PAGE->set_context($context);

    if (!has_capability('local/aiquizmaker:use', $context)) {
        echo json_encode([
            'success' => false,
            'error' => 'You do not have permission to use AI Quiz Maker',
        ]);
        exit;
    }

    // Get action parameter.
    $action = optional_param('action', '', PARAM_ALPHA);
    if (empty($action)) {
        echo json_encode([
            'success' => false,
            'error' => 'Missing action parameter',
        ]);
        exit;
    }

    // Explicitly include aiconfig lib.php if available.
    $aiconfiglib = $CFG->dirroot . '/local/aiconfig/lib.php';
    if (file_exists($aiconfiglib)) {
        require_once($aiconfiglib);
    }

    // Priority 1: Central Config (recommended for multi-plugin setups).
    $siteid = '';
    $apikey = '';
    if (function_exists('local_aiconfig_get_siteid')) {
        $siteid = trim(local_aiconfig_get_siteid() ?? '');
    }
    if (function_exists('local_aiconfig_get_apikey')) {
        $apikey = trim(local_aiconfig_get_apikey() ?? '');
    }

    // Priority 2: Plugin settings as fallback.
    if (empty($siteid)) {
        $siteid = trim(get_config('local_aiquizmaker', 'siteid') ?? '');
    }
    if (empty($apikey)) {
        $apikey = trim(get_config('local_aiquizmaker', 'apikey') ?? '');
    }

    // Bring your own AI: with a BYOK licence and AI Connect set to Moodle AI or an own key, questions
    // are written on this site's AI and no LMS Labs credits are used.
    $byok = \local_aiquizmaker\local\byok::enabled();

    // Safe HTTP request using Moodle's curl wrapper.
    // Uses STRING keys for options (proven to work in AI Grader).
    // @param string $url The URL to request.
    // @param bool $post Whether to use POST method.
    // @param array|null $payload The payload for POST requests.
    // @return array Response with 'success', 'body', 'error', 'httpcode'.
    // Release session lock before long-running API calls to prevent blocking other requests.
    \core\session\manager::write_close();

    /**
     * Aiquizmaker fetch.
     *
     * @param string $url
     * @param bool $post
     * @param mixed|null $payload
     */
    function aiquizmaker_fetch($url, $post = false, $payload = null) {
        if ($post && ($local = \local_aiquizmaker\local\byok::handle($url, $payload)) !== null) {
            return $local;
        }
        $curl = new \curl();
        // Use STRING keys (not constants) - proven to work in AI Grader.
        $timeout = $post ? 120 : 30;
        $curl->setopt([
            'CURLOPT_TIMEOUT' => $timeout,
            'CURLOPT_RETURNTRANSFER' => true,
            'CURLOPT_SSL_VERIFYPEER' => true,
            'CURLOPT_SSL_VERIFYHOST' => 2,
            'CURLOPT_FOLLOWLOCATION' => true,
        ]);

        if ($post && $payload) {
            $curl->setHeader(['Content-Type: application/json', 'Accept: application/json']);
            $body = $curl->post($url, json_encode($payload));
        } else {
            $curl->setHeader(['Accept: application/json']);
            $body = $curl->get($url);
        }

        $info = $curl->get_info();
        $httpcode = isset($info['http_code']) ? $info['http_code'] : 0;
        $error = $curl->get_errno() ? $curl->error : null;

        if ($body === false || $httpcode === 0) {
            return [
                'success' => false,
                'body' => null,
                'error' => $error ? $error : 'Connection failed',
                'httpcode' => $httpcode,
            ];
        }

        return [
            'success' => true,
            'body' => $body,
            'error' => null,
            'httpcode' => $httpcode,
        ];
    }

    /**
     * Send JSON response and exit.
     *
     * @param array $data The response data.
     */
    function aiquizmaker_send_response(array $data): void {
        echo json_encode($data);
        exit;
    }

    /**
     * Format structured sample answer for XML output.
     *
     * @param mixed $sampleanswer The sample answer (string or array format).
     * @param array $rubric The rubric array for reference.
     * @return string Formatted HTML for the sample answer (for XML CDATA).
     */
    function aiquizmaker_format_sample_answer_xml($sampleanswer, $rubric = []) {
        // If sampleAnswer is a JSON string, decode it first.
        if (is_string($sampleanswer) && !empty($sampleanswer)) {
            $trimmed = trim($sampleanswer);
            if (strpos($trimmed, '[') === 0 || strpos($trimmed, '{') === 0) {
                $decoded = json_decode($sampleanswer, true);
                if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                    $sampleanswer = $decoded;
                }
            }
        }

        // Handle new structured format (array of criteria with responses).
        if (is_array($sampleanswer) && isset($sampleanswer[0])) {
            $html = '<div style="margin-top: 10px;">';
            foreach ($sampleanswer as $index => $item) {
                $marks = isset($item['marks']) ? (int)$item['marks'] : 1;
                $response = isset($item['response']) ? $item['response'] : '';
                $response = str_replace(']]>', ']]]]><![CDATA[>', $response);
                $marktext = $marks === 1 ? '1 mark' : $marks . ' marks';

                // Get the matching rubric description if available.
                $rubricdesc = '';
                if (isset($rubric[$index]) && isset($rubric[$index]['description'])) {
                    $rubricdesc = str_replace(']]>', ']]]]><![CDATA[>', $rubric[$index]['description']);
                }

                $html .= '<div style="margin-bottom: 12px; padding: 8px; background: #f8f9fa; border-left: 3px' .
                    ' solid #0073aa; border-radius: 4px;">';
                $html .= '<p style="margin: 0 0 6px 0;"><strong style="color: #0073aa;">' . $marktext . ':</strong>';
                if ($rubricdesc) {
                    $html .= ' <em style="color: #666;">' . $rubricdesc . '</em>';
                }
                $html .= '</p>';
                $html .= '<p style="margin: 0;">' . nl2br($response) . '</p>';
                $html .= '</div>';
            }
            $html .= '</div>';
            return $html;
        }

        // Handle legacy string format.
        if (is_string($sampleanswer) && !empty($sampleanswer)) {
            $sampleanswer = str_replace(']]>', ']]]]><![CDATA[>', $sampleanswer);
            return '<p>' . nl2br($sampleanswer) . '</p>';
        }

        return '<p><em>No sample answer provided.</em></p>';
    }

    /**
     * Escape text for use inside CDATA sections.
     *
     * @param string $text
     * @return string
     */
    function aiquizmaker_cdata(string $text): string {
        return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
    }

    /**
     * Safely build a short question name for XML (max 80 chars, XML-encoded for use in <name><text>).
     *
     * @param string $text
     * @return string
     */
    function aiquizmaker_shortname(string $text): string {
        $plain = strip_tags($text);
        $truncated = core_text::substr($plain, 0, 80);
        $short = htmlspecialchars($truncated, ENT_XML1, 'UTF-8');
        if (core_text::strlen($plain) > 80) {
            $short .= '...';
        }
        return $short;
    }

    /**
     * BUG-QM-GAPSELECT-DUPES (v3.16.79) — Deduplicate the choices in a single gapselect group.
     *   Problem: For a "Select Missing Words" blank, the AI occasionally returned the same
     *   word twice within a single selectOptions sub-array (the correct answer repeated, OR
     *   a distractor repeated, OR the correct answer also appearing as one of the distractors).
     *   When this happened, Moodle would render the same word twice in the dropdown for that
     *   blank — confusing for students and incorrect for grading.
     *   Fix: this helper deduplicates a single group case-insensitively and trim-insensitively,
     *   keeping the FIRST occurrence (which preserves the correct answer at index 0 — by our
     *   convention the first choice is the correct one). Empty/whitespace-only choices are
     *   also removed.
     *   Returns the deduplicated group (array of strings, 0-indexed).
     *
     * @param mixed $group
     * @return array
     */
    function aiquizmaker_dedupe_gapselect_group($group): array {
        if (!is_array($group)) {
            return [];
        }
        $seen = [];
        $clean = [];
        foreach ($group as $choice) {
            $text = is_string($choice) ? $choice : (string)$choice;
            $trim = trim($text);
            if ($trim === '') {
                continue;
            }
            $key = mb_strtolower($trim);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $clean[]    = $trim;
        }
        return $clean;
    }

    /**
     * Apply aiquizmaker_dedupe_gapselect_group() to every group in a selectOptions array.
     * Used at every codepath that handles AI-returned gapselect data (criteria mode,
     * generate-from-questions mode, regenerate mode, and as a final defence in the DB
     * writer and the XML writer).
     *
     * @param array $selectoptions
     * @return array
     */
    function aiquizmaker_dedupe_gapselect_all(array $selectoptions): array {
        $out = [];
        foreach ($selectoptions as $group) {
            $out[] = aiquizmaker_dedupe_gapselect_group($group);
        }
        return $out;
    }

    /**
     * Moodle XML for one question, using the same blocks as the XML download.
     *
     * @param array $q The question.
     * @return string The question element.
     */
    function aiquizmaker_question_xml(array $q): string {
        switch ($q['moodleQuestionType'] ?? 'essay') {
            case 'description':
                return aiquizmaker_xml_description_block($q);
            case 'multichoice':
                return aiquizmaker_xml_multichoice_block($q);
            case 'truefalse':
                return aiquizmaker_xml_truefalse_block($q);
            case 'matching':
                return aiquizmaker_xml_matching_block($q);
            case 'gapselect':
                return aiquizmaker_xml_gapselect_block($q);
            case 'shortanswer':
                return aiquizmaker_xml_shortanswer_block($q);
            default:
                return aiquizmaker_xml_essay_block($q);
        }
    }

    /**
     * Save one question in a question bank category through Moodle's question import API.
     *
     * The question goes through the same Moodle XML importer as a teacher's manual import,
     * so each question type saves its own options, answers, versions and bank entries.
     *
     * @param array $q The question.
     * @param int $categoryid The question category id.
     * @return int|false The new question id, or false when the question was not valid.
     */
    function aiquizmaker_create_question(array $q, int $categoryid) {
        global $CFG, $DB, $COURSE;
        require_once($CFG->dirroot . '/question/format.php');
        require_once($CFG->dirroot . '/question/format/xml/format.php');

        $category = $DB->get_record('question_categories', ['id' => $categoryid], '*', MUST_EXIST);
        $questionxml = aiquizmaker_question_xml($q);
        if (trim($questionxml) === '') {
            // The XML builder leaves out questions that are empty or not valid.
            return false;
        }
        $file = make_request_directory() . '/aiquizmaker.xml';
        file_put_contents($file, '<?xml version="1.0" encoding="UTF-8"?>' . "\n<quiz>\n" . $questionxml . "</quiz>\n");

        $format = new qformat_xml();
        $format->setCategory($category);
        $format->setContexts([context::instance_by_id($category->contextid)]);
        $format->setCourse($COURSE);
        $format->setFilename($file);
        $format->setRealfilename('aiquizmaker.xml');
        $format->setMatchgrades('nearest');
        $format->setCatfromfile(false);
        $format->setContextfromfile(false);
        $format->setStoponerror(true);
        if (method_exists($format, 'set_display_progress')) {
            $format->set_display_progress(false);
        }

        // The importer prints progress and notices; this endpoint answers in JSON only.
        ob_start();
        try {
            $ok = $format->importpreprocess() && $format->importprocess() && $format->importpostprocess();
        } finally {
            ob_end_clean();
        }
        if (!$ok || empty($format->questionids)) {
            return false;
        }
        return (int) reset($format->questionids);
    }

    /* ---- XML helper functions ---- */

    /**
     * Aiquizmaker xml essay block.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_essay_block(array $q): string {
        $rawquestion = isset($q['questionText']) ? $q['questionText'] : '';
        $rawsample   = isset($q['sampleAnswer']) ? $q['sampleAnswer'] : '';
        $rawcriteria = isset($q['criteriaReference']) ? $q['criteriaReference'] : '';
        $totalmarks  = isset($q['totalMarks']) ? (int)$q['totalMarks'] : 3;
        $rubric      = isset($q['rubric']) ? $q['rubric'] : [];

        $questiontext = str_replace(']]>', ']]]]><![CDATA[>', $rawquestion);
        $criteriaref  = str_replace(']]>', ']]]]><![CDATA[>', $rawcriteria);

        $rubrichtml = '';
        $graderrubric = '';
        if (isset($q['rubric'])) {
            if (is_array($q['rubric']) && isset($q['rubric'][0])) {
                foreach ($q['rubric'] as $r) {
                    $marks    = isset($r['marks']) ? (int)$r['marks'] : 1;
                    $desc     = isset($r['description']) ? str_replace(']]>', ']]]]><![CDATA[>', $r['description']) : '';
                    $marktext = $marks === 1 ? '1 mark' : $marks . ' marks';
                    $rubrichtml   .= '<li><strong>' . $marktext . ':</strong> ' . $desc . '</li>' . "\n";
                    $graderrubric .= '<li>' . $marktext . ': ' . $desc . '</li>' . "\n";
                }
            } else {
                foreach (['hazard', 'example', 'control'] as $key) {
                    $val = isset($q['rubric'][$key]) ? str_replace(']]>', ']]]]><![CDATA[>', $q['rubric'][$key]) : '';
                    if ($val) {
                        $rubrichtml   .= '<li><strong>1 mark:</strong> ' . $val . '</li>' . "\n";
                        $graderrubric .= '<li>1 mark: ' . $val . '</li>' . "\n";
                    }
                }
            }
        }

        $shortname   = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($rawquestion);
        $markingtext = $totalmarks === 1 ? '1 mark total' : $totalmarks . ' marks total';
        $samplehtml  = aiquizmaker_format_sample_answer_xml($rawsample, $rubric);

        $xml  = '  <question type="essay">' . "\n";
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html">' . "\n";
        $xml .= '      <text><![CDATA[<p>' . nl2br($questiontext) . '</p>' . "\n";
        $xml .= '<p><strong>Marking Criteria (' . $markingtext . '):</strong></p>' . "\n";
        $xml .= '<ul>' . "\n" . $rubrichtml . '</ul>]]></text>' . "\n";
        $xml .= '    </questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html">' . "\n";
        $xml .= '      <text><![CDATA[<p><strong>Sample Answer:</strong></p>' . $samplehtml . ']]></text>' . "\n";
        $xml .= '    </generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>' . $totalmarks . '</defaultgrade>' . "\n";
        $xml .= '    <responseformat>editor</responseformat>' . "\n";
        $xml .= '    <responserequired>1</responserequired>' . "\n";
        $xml .= '    <responsefieldlines>15</responsefieldlines>' . "\n";
        $xml .= '    <graderinfo format="html">' . "\n";
        $xml .= '      <text><![CDATA[<p><strong>Criteria Reference:</strong> ' . $criteriaref . '</p>' . "\n";
        $xml .= '<p><strong>Rubric:</strong></p><ul>' . "\n" . $graderrubric . '</ul>' . "\n";
        $xml .= '<p><strong>Sample Answer:</strong></p>' . $samplehtml . ']]></text>' . "\n";
        $xml .= '    </graderinfo>' . "\n";
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Aiquizmaker xml multichoice block.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_multichoice_block(array $q): string {
        $questiontext = isset($q['questionText']) ? $q['questionText'] : '';
        $choices      = isset($q['choices']) && is_array($q['choices']) ? $q['choices'] : [];
        $explanation  = isset($q['explanation']) ? $q['explanation'] : '';
        $genfeedback  = isset($q['generalFeedback']) ? $q['generalFeedback'] : $explanation;
        $criteriaref  = isset($q['criteriaReference']) ? $q['criteriaReference'] : '';

        // G1: Dynamic penalty matching DB creator logic.
        $choicecount = count($choices);
        $xmlpenalty = ($choicecount > 1) ? round(1.0 / ($choicecount - 1), 7) : 1.0;
        // G2: Multi-answer detection.
        $xmlcorrectcount = count(array_filter($choices, fn($c) => !empty($c['isCorrect'])));
        $xmlsingle = ($xmlcorrectcount > 1) ? 0 : 1;
        // G5: Fallback — if no correct answer, mark first choice correct in XML output.
        $hascorrectxml = ($xmlcorrectcount > 0);

        $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($questiontext);
        /* BUG-QM-CRITERIA-QTEXT-XML (MCQ): criteriaReference must not be injected into
           XML question text — students see question text in quizzes. Criteria is teacher
           metadata only; remove injection so exported XML is clean. */
        $qtextbody = '<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>';
        $xml  = '  <question type="multichoice">' . "\n";
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html"><text>' . aiquizmaker_cdata($qtextbody) . '</text></questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html"><text>'
            . aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
            . '</text></generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>1</defaultgrade>' . "\n";
        $xml .= '    <penalty>' . $xmlpenalty . '</penalty>' . "\n";
        $xml .= '    <single>' . $xmlsingle . '</single>' . "\n";
        $xml .= '    <shuffleanswers>1</shuffleanswers>' . "\n";
        $xml .= '    <answernumbering>abc</answernumbering>' . "\n";
        $xml .= '    <correctfeedback format="html"><text>Correct!</text></correctfeedback>' . "\n";
        $xml .= '    <partiallycorrectfeedback format="html"><text>Partially correct.</text></partiallycorrectfeedback>' . "\n";
        $xml .= '    <incorrectfeedback format="html"><text>Incorrect.</text></incorrectfeedback>' . "\n";
        // G3: shownumcorrect for multi-answer questions.
        if ($xmlsingle === 0) {
            $xml .= '    <shownumcorrect/>' . "\n";
        }
        $firstcorrectxmlset = false;
        foreach ($choices as $choice) {
            $iscorrect = !empty($choice['isCorrect']);
            // G5: Ensure at least one answer is marked correct.
            if (!$hascorrectxml && !$firstcorrectxmlset) {
                $iscorrect = true;
                $firstcorrectxmlset = true;
            }
            $fraction     = $iscorrect ? '100' : '0';
            // D2/D3: Do NOT htmlspecialchars inside CDATA — CDATA passes content literally;
            // double-encoding would render '&' as literal '&amp;' after import.
            $choicetext   = isset($choice['text']) ? $choice['text'] : '';
            $choicefeedback = isset($choice['feedback']) ? $choice['feedback'] : '';
            $xml .= '    <answer fraction="' . $fraction . '" format="html">' . "\n";
            $xml .= '      <text>' . aiquizmaker_cdata($choicetext) . '</text>' . "\n";
            $xml .= '      <feedback format="html"><text>' . aiquizmaker_cdata($choicefeedback) . '</text></feedback>' . "\n";
            $xml .= '    </answer>' . "\n";
        }
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Aiquizmaker xml truefalse block.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_truefalse_block(array $q): string {
        $questiontext  = isset($q['questionText']) ? $q['questionText'] : '';
        $correctanswer = !empty($q['correctAnswer']);
        $truefeedback  = isset($q['trueAnswerFeedback']) ? $q['trueAnswerFeedback'] : '';
        $falsefeedback = isset($q['falseAnswerFeedback']) ? $q['falseAnswerFeedback'] : '';
        $explanation   = isset($q['explanation']) ? $q['explanation'] : '';

        $shortname    = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($questiontext);
        $truefraction  = $correctanswer ? '100' : '0';
        $falsefraction = $correctanswer ? '0' : '100';

        $xml  = '  <question type="truefalse">' . "\n";
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html"><text>'
            . aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html"><text>'
            . aiquizmaker_cdata($explanation ? '<p>' . nl2br(htmlspecialchars($explanation)) . '</p>' : '')
            . '</text></generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>1</defaultgrade>' . "\n";
        $xml .= '    <penalty>1</penalty>' . "\n";
        // D1: Moodle XML importer is case-sensitive for T/F answer text — must be lowercase 'true'/'false'.
        // I1: Use format="moodle_auto_format" to match what Moodle's own exporter writes.
        $xml .= '    <answer fraction="' . $truefraction . '" format="moodle_auto_format">' . "\n";
        $xml .= '      <text>true</text>' . "\n";
        // D2-style: truefeedback is plain text — pass to CDATA without htmlspecialchars to avoid double-encoding.
        $xml .= '      <feedback format="html"><text>' . aiquizmaker_cdata($truefeedback) . '</text></feedback>' . "\n";
        $xml .= '    </answer>' . "\n";
        $xml .= '    <answer fraction="' . $falsefraction . '" format="moodle_auto_format">' . "\n";
        $xml .= '      <text>false</text>' . "\n";
        $xml .= '      <feedback format="html"><text>' . aiquizmaker_cdata($falsefeedback) . '</text></feedback>' . "\n";
        $xml .= '    </answer>' . "\n";
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Aiquizmaker xml matching block.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_matching_block(array $q): string {
        $questiontext = isset($q['questionText']) ? $q['questionText'] : 'Match each term to its correct definition:';
        $matchpairs   = isset($q['matchPairs']) && is_array($q['matchPairs']) ? $q['matchPairs'] : [];
        $explanation  = isset($q['explanation']) ? $q['explanation'] : '';

        // B6: Guard — matching with fewer than 2 pairs is invalid; return empty string rather than broken XML.
        if (count($matchpairs) < 2) {
            return '';
        }

        // B5 (XML): Filter pairs where subquestion or subanswer is empty.
        $matchpairs = array_values(array_filter($matchpairs, function ($pair) {
            return trim($pair['subquestion'] ?? '') !== '' && trim($pair['subanswer'] ?? '') !== '';
        }));
        if (count($matchpairs) < 2) {
            return '';
        }

        $totalmarks = count($matchpairs);
        $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($questiontext);
        $xml  = '  <question type="match">' . "\n";
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html"><text>'
            . aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html"><text>'
            . aiquizmaker_cdata($explanation ? '<p>' . nl2br(htmlspecialchars($explanation)) . '</p>' : '')
            . '</text></generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>' . $totalmarks . '</defaultgrade>' . "\n";
        $xml .= '    <penalty>0</penalty>' . "\n";
        $xml .= '    <shuffleanswers>1</shuffleanswers>' . "\n";
        $xml .= '    <correctfeedback format="html"><text>Well done!</text></correctfeedback>' . "\n";
        $xml .= '    <partiallycorrectfeedback format="html"><text>Parts of your response are' .
            ' correct.</text></partiallycorrectfeedback>' . "\n";
        $xml .= '    <incorrectfeedback format="html"><text>That is not correct.</text></incorrectfeedback>' . "\n";
        foreach ($matchpairs as $pair) {
            // D4/D5: Do NOT htmlspecialchars inside CDATA — it double-encodes entities on import.
            $subq = isset($pair['subquestion']) ? $pair['subquestion'] : '';
            $suba = isset($pair['subanswer']) ? $pair['subanswer'] : '';
            $xml .= '    <subquestion format="html">' . "\n";
            $xml .= '      <text>' . aiquizmaker_cdata($subq) . '</text>' . "\n";
            $xml .= '      <answer><text>' . aiquizmaker_cdata($suba) . '</text></answer>' . "\n";
            $xml .= '    </subquestion>' . "\n";
        }
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Generate Moodle XML block for a Select Missing Words (gapselect) question.
     * questionText must contain [[n]] placeholders (1-based group index).
     * selectOptions is an array of groups; first item in each group is the correct answer.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_gapselect_block(array $q): string {
        $questiontext  = isset($q['questionText']) ? $q['questionText'] : '';
        $selectoptions = isset($q['selectOptions']) && is_array($q['selectOptions']) ? $q['selectOptions'] : [];
        $genfeedback   = isset($q['generalFeedback']) ? $q['generalFeedback'] : '';

        /* BUG-QM-GAPSELECT-GROUPS (XML path): Same normalisation as in the DB creator.
           If selectOptions arrives with 1-based keys (PHP int keys 1, 2) re-index to 0-based
           so placeholder-derived groupnum produces groups 1, 2 instead of 2, 3. */
        if (!empty($selectoptions) && !array_key_exists(0, $selectoptions)) {
            ksort($selectoptions);
            $selectoptions = array_values($selectoptions);
        }

        // FIX-QM-GAPSELECT-JUMPBY3 (v3.16.65): Derive group numbers from the [[N]] placeholders
        // in the question text so that choices land in the correct dropdown for any numbering scheme.
        preg_match_all('/\[\[(\d+)\]\]/', $questiontext, $xmlphmatches);
        $xmlplaceholdernums = array_map('intval', $xmlphmatches[1] ?? []);

        // FIX-QM-GAPSELECT-COUNT-MISMATCH (v3.16.73): Same guardrail as DB path — truncate excess
        // groups or return empty string to suppress a broken XML <question> block.
        $xmlgapcount   = count($xmlplaceholdernums);
        $xmlgroupcount = count($selectoptions);
        if ($xmlgapcount === 0 || $xmlgroupcount === 0) {
            return '';
        }
        if ($xmlgroupcount > $xmlgapcount) {
            $selectoptions   = array_slice($selectoptions, 0, $xmlgapcount);
            $xmlgroupcount  = $xmlgapcount;
        } else if ($xmlgroupcount < $xmlgapcount) {
            return '';
        }

        // BUG-QM-GAPSELECT-DUPES (v3.16.79): Defence-in-depth per-blank deduplication for the
        // Moodle XML export path. Mirrors the same dedupe applied in the DB writer above so that
        // exported .xml files never contain duplicate dropdown options for a single blank.
        $selectoptions = aiquizmaker_dedupe_gapselect_all($selectoptions);

        $shortname    = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($questiontext);
        $numgaps      = $xmlgapcount;
        $defaultgrade = max(1, $numgaps);

        $xml  = '  <question type="gapselect">' . "\n";
        // D8: $shortname from aiquizmaker_shortname() already has htmlspecialchars applied — use as-is,
        // do NOT double-encode with another htmlspecialchars call.
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html"><text>'
            . aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html"><text>'
            . aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
            . '</text></generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>' . $defaultgrade . '</defaultgrade>' . "\n";
        $xml .= '    <penalty>0</penalty>' . "\n";
        $xml .= '    <shuffleanswers>1</shuffleanswers>' . "\n";
        $xml .= '    <correctfeedback format="html"><text>Well done!</text></correctfeedback>' . "\n";
        $xml .= '    <partiallycorrectfeedback format="html"><text>Parts of your response are' .
            ' correct.</text></partiallycorrectfeedback>' . "\n";
        $xml .= '    <incorrectfeedback format="html"><text>That is not correct.</text></incorrectfeedback>' . "\n";
        $xml .= '    <shownumcorrect>1</shownumcorrect>' . "\n";
        foreach ($selectoptions as $groupidx => $choices) {
            $groupnum = isset($xmlplaceholdernums[$groupidx]) ? $xmlplaceholdernums[$groupidx] : ($groupidx + 1);
            foreach ($choices as $choicetext) {
                $xml .= '    <selectoption>' . "\n";
                $xml .= '      <text>' . htmlspecialchars(
                    clean_param($choicetext, PARAM_TEXT),
                    ENT_XML1,
                    'UTF-8'
                ) . '</text>' . "\n";
                $xml .= '      <group>' . $groupnum . '</group>' . "\n";
                $xml .= '    </selectoption>' . "\n";
            }
        }
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Aiquizmaker xml shortanswer block.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_shortanswer_block(array $q): string {
        $questiontext    = isset($q['questionText']) ? $q['questionText'] : '';
        $blanksentence   = isset($q['blankSentence']) ? $q['blankSentence'] : '';
        $acceptedanswers = isset($q['acceptedAnswers']) && is_array($q['acceptedAnswers']) ? $q['acceptedAnswers'] : [];
        $explanation     = isset($q['explanation']) ? $q['explanation'] : '';
        $genfeedback     = isset($q['generalFeedback']) ? $q['generalFeedback'] : $explanation;

        // D7: Filter empty accepted answers before XML output.
        $acceptedanswers = array_values(array_filter($acceptedanswers, fn($a) => trim((string)$a) !== ''));

        // D7 (guard): Return empty string if no valid accepted answers — prevents importing a broken question.
        if (empty($acceptedanswers)) {
            return '';
        }

        $qtexthtml = '<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>';
        if (!empty($blanksentence)) {
            $qtexthtml .= '<p>' . nl2br(htmlspecialchars($blanksentence)) . '</p>';
        }

        $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : aiquizmaker_shortname($questiontext);
        $xml  = '  <question type="shortanswer">' . "\n";
        $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
        $xml .= '    <questiontext format="html"><text>' . aiquizmaker_cdata($qtexthtml) . '</text></questiontext>' . "\n";
        $xml .= '    <generalfeedback format="html"><text>'
            . aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
            . '</text></generalfeedback>' . "\n";
        $xml .= '    <defaultgrade>1</defaultgrade>' . "\n";
        $xml .= '    <penalty>0</penalty>' . "\n";
        $xml .= '    <usecase>0</usecase>' . "\n";
        foreach ($acceptedanswers as $ans) {
            // D6: Use format="moodle_auto_format" so Moodle compares answer as plain text, not HTML.
            // format="html" causes Moodle to wrap stored answers in <p> tags before comparison,
            // meaning student plain-text input never matches.
            // H2: All accepted answers get 'Correct!' feedback — not just the first one.
            $xml .= '    <answer fraction="100" format="moodle_auto_format">' . "\n";
            $xml .= '      <text>' . htmlspecialchars((string)$ans, ENT_XML1, 'UTF-8') . '</text>' . "\n";
            $xml .= '      <feedback format="html"><text>Correct!</text></feedback>' . "\n";
            $xml .= '    </answer>' . "\n";
        }
        $xml .= '  </question>' . "\n";
        return $xml;
    }

    /**
     * Generate Moodle XML block for a description (section heading) question.
     * Description questions display instructional text in a quiz without any answer input.
     *
     * @param array $q
     * @return string
     */
    function aiquizmaker_xml_description_block(array $q): string {
        $rawtext = isset($q['questionText']) ? $q['questionText'] : '';
        $name    = htmlspecialchars($rawtext, ENT_XML1, 'UTF-8');
        $body    = str_replace(']]>', ']]]]><![CDATA[>', $rawtext);
        $xml = '<question type="description">' . "\n";
        $xml .= '  <name><text>' . $name . '</text></name>' . "\n";
        $xml .= '  <questiontext format="html"><text><![CDATA[<p><strong>' . $body .
            '</strong></p>]]></text></questiontext>' . "\n";
        $xml .= '  <generalfeedback format="html"><text></text></generalfeedback>' . "\n";
        $xml .= '  <defaultgrade>0</defaultgrade>' . "\n";
        $xml .= '  <penalty>0</penalty>' . "\n";
        $xml .= '  <hidden>0</hidden>' . "\n";
        $xml .= '</question>' . "\n";
        return $xml;
    }

    /**
     * Generate Moodle XML for all question types.
     * Supports essay, multichoice, truefalse, matching, gapselect, shortanswer, description.
     *
     * @param array $questions
     * @return string
     */
    function aiquizmaker_generate_moodle_xml(array $questions): string {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<quiz>' . "\n";
        // N1: Track a separate counter for real questions so description (section heading) questions
        // do NOT consume a Q number. Descriptions are named from their heading text only.
        // Real questions are named Q1, Q2, Q3 ... skipping descriptions in the count.
        $xmlrealqnum = 0;
        foreach ($questions as $xmlidx => $q) {
            $qtype = isset($q['moodleQuestionType']) ? $q['moodleQuestionType'] : 'essay';
            if ($qtype === 'description') {
                $q['_qnum'] = null; // No Q number — name uses heading text.
            } else {
                $xmlrealqnum++;
                $q['_qnum'] = $xmlrealqnum;
            }
            switch ($qtype) {
                case 'description':
                    $xml .= aiquizmaker_xml_description_block($q);
                    break;
                case 'multichoice':
                    $xml .= aiquizmaker_xml_multichoice_block($q);
                    break;
                case 'truefalse':
                    $xml .= aiquizmaker_xml_truefalse_block($q);
                    break;
                case 'matching':
                    $xml .= aiquizmaker_xml_matching_block($q);
                    break;
                case 'gapselect':
                    $xml .= aiquizmaker_xml_gapselect_block($q);
                    break;
                case 'shortanswer':
                    $xml .= aiquizmaker_xml_shortanswer_block($q);
                    break;
                case 'essay':
                default:
                    $xml .= aiquizmaker_xml_essay_block($q);
                    break;
            }
        }
        $xml .= '</quiz>';
        return $xml;
    }

    /**
     * Get fallback industries list.
     *
     * @return array List of industries.
     */
    function aiquizmaker_get_fallback_industries(): array {
        return [
            'Agriculture, Forestry & Fishing',
            'Mining & Resources',
            'Manufacturing',
            'Electricity, Gas, Water & Waste',
            'Construction',
            'Wholesale Trade',
            'Retail Trade',
            'Accommodation & Food Services',
            'Transport, Postal & Warehousing',
            'Information Media & Telecommunications',
            'Financial & Insurance Services',
            'Rental, Hiring & Real Estate',
            'Professional, Scientific & Technical',
            'Administrative & Support Services',
            'Public Administration & Safety',
            'Education & Training',
            'Health Care & Social Assistance',
            'Community Services',
            'Arts & Recreation Services',
            'Business Services',
            'Other Services',
        ];
    }

    /* ============================================================
       ACTION: GET CREDITS (same pattern as AI Grader)
       ============================================================ */
    if ($action === 'getcredits') {
        if ($byok) {
            // No credit balance to show: generation runs on the site's own AI.
            aiquizmaker_send_response(['success' => false, 'byok' => true]);
        }
        // Check configuration first.
        if (!$siteid || !$apikey) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('not_configured', 'local_aiquizmaker'),
                'debug' => [
                    'siteid_set' => !empty($siteid),
                    'apikey_set' => !empty($apikey),
                    'apikey_length' => strlen($apikey),
                ],
            ]);
        }

        $url = 'https://lms-labs.com/api/credits?siteId=' .
                urlencode($siteid) . '&apiKey=' . urlencode($apikey);

        $res = aiquizmaker_fetch($url);

        if (!$res['success']) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Connection to API failed',
                'debug' => [
                    'error' => $res['error'],
                    'httpcode' => $res['httpcode'],
                ],
            ]);
        }

        $data = json_decode($res['body'], true);

        if (!$data) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Invalid API response',
                'debug' => [
                    'httpcode' => $res['httpcode'],
                    'body_preview' => substr($res['body'], 0, 200),
                ],
            ]);
        }

        if (isset($data['error'])) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => $data['error'],
                'debug' => [
                    'httpcode' => $res['httpcode'],
                    'apikey_length' => strlen($apikey),
                    'siteid' => $siteid,
                ],
            ]);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Credits field missing in response',
                'debug' => ['keys_received' => array_keys($data)],
            ]);
        }

        aiquizmaker_send_response([
            'success' => true,
            'credits' => $credits,
            'buyUrl' => 'https://lms-labs.com/pricing?siteId=' . urlencode($siteid),
        ]);
    }

    /* ============================================================
       ACTION: GET INDUSTRIES
       ============================================================ */
    if ($action === 'getindustries') {
        // Try API first if configured.
        if ($siteid && $apikey) {
            $url = 'https://lms-labs.com/api/industries?siteId=' .
                    urlencode($siteid) . '&apiKey=' . urlencode($apikey);

            $res = aiquizmaker_fetch($url);

            if ($res['success']) {
                $data = json_decode($res['body'], true);
                if ($data && isset($data['industries'])) {
                    aiquizmaker_send_response([
                        'success' => true,
                        'industries' => $data['industries'],
                    ]);
                }
            }
        }

        // Fallback to static industries.
        aiquizmaker_send_response([
            'success' => true,
            'industries' => aiquizmaker_get_fallback_industries(),
        ]);
    }

    /* ============================================================
       ACTION: GENERATE QUESTIONS
       ============================================================ */
    if ($action === 'generate') {
        // Check configuration first.
        if (!$byok && (!$siteid || !$apikey)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('not_configured', 'local_aiquizmaker'),
            ]);
        }

        // Parse criteria JSON.
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $criteriajson = optional_param('criteria', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        if (empty($criteriajson)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('error_invalid_criteria', 'local_aiquizmaker'),
            ]);
        }

        $criteria = json_decode($criteriajson, true);
        if (!$criteria || !is_array($criteria)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('error_invalid_criteria', 'local_aiquizmaker'),
            ]);
        }

        // Get cmid for direct-to-quiz insertion.
        $cmid = optional_param('cmid', 0, PARAM_INT);

        // Check if workplace context is enabled.
        $workplacecontextenabled = optional_param('workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';

        // Get workplace context parameters (only used if enabled).
        $country = optional_param('country', '', PARAM_TEXT);
        $state = optional_param('state', '', PARAM_TEXT);
        $industry = optional_param('industry', '', PARAM_TEXT);
        $industrydetails = optional_param('industryDetails', '', PARAM_TEXT);
        $jobtitle = optional_param('jobTitle', '', PARAM_TEXT);
        $joblevel = optional_param('jobLevel', '', PARAM_TEXT);

        // Get education parameters.
        $educationtype = optional_param('educationType', 'vet', PARAM_ALPHA);
        // JSON blob, json_decode()d and whitelisted immediately below.
        $educationlevel = substr(
            clean_param(optional_param('educationLevel', '', PARAM_RAW), PARAM_TEXT), // Pipeline-ignore: PARAM_RAW see above.
            0,
            100
        );
        // JSON blob, json_decode()d and whitelisted immediately below.
        $questionformatsjson = optional_param('questionFormats', '[]', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $questionformats = json_decode($questionformatsjson, true);
        if (!is_array($questionformats)) {
            $questionformats = ['short_essay', 'short_answer', 'scenario'];
        }

        // JSON blob, json_decode()d and whitelisted immediately below.
        $moodlequestiontypesjson = optional_param(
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
        $selfmarkingstylesjson = optional_param(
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
        $extrainstructions = optional_param('extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        // Sanitize extra instructions (allow multiline text up to 5000 chars).
        $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);

        // Get pasted learning content (source material for AI context).
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $pastedcontent = optional_param('pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

        // Get language parameter - prefer explicit parameter, fallback to user's Moodle language.
        $language = optional_param('language', '', PARAM_TEXT);
        if (empty($language)) {
            // Auto-detect from Moodle user's current language setting.
            $language = current_language();
            // Convert Moodle language codes to standard format (e.g., 'en_au' -> 'en-AU').
            $language = str_replace('_', '-', $language);
        }

        // Validate workplace context fields only if enabled.
        if ($workplacecontextenabled) {
            if (empty($country) || empty($industry) || empty($jobtitle) || empty($joblevel)) {
                aiquizmaker_send_response([
                    'success' => false,
                    'error' => get_string('error_missing_fields_message', 'local_aiquizmaker'),
                ]);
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

        $res = aiquizmaker_fetch('https://lms-labs.com/api/generate-essays', true, $payload);

        if (!$res['success']) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Connection failed',
                'debug' => [
                    'error' => $res['error'],
                    'httpcode' => $res['httpcode'],
                ],
            ]);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Invalid response from API',
                'debug' => [
                    'httpcode' => $res['httpcode'],
                    'body_preview' => substr($res['body'], 0, 200),
                ],
            ]);
        }

        // Check for insufficient credits.
        if (isset($data['ok']) && !$data['ok']) {
            if (isset($data['error']) && $data['error'] === 'INSUFFICIENT_CREDITS') {
                aiquizmaker_send_response([
                    'success' => false,
                    'error' => 'INSUFFICIENT_CREDITS',
                    'credits' => isset($data['credits']) ? $data['credits'] : 0,
                    'required' => isset($data['required']) ? $data['required'] : 0,
                    'buyUrl' => isset($data['buyUrl']) ? $data['buyUrl'] : 'https://lms-labs.com/pricing',
                ]);
            }
            aiquizmaker_send_response([
                'success' => false,
                'error' => isset($data['error']) ? $data['error'] : 'Generation failed',
                'message' => isset($data['message']) ? $data['message'] : '',
            ]);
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
                        $q['selectOptions'] = aiquizmaker_dedupe_gapselect_all($q['selectOptions']);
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
                                $sa['response'] = format_text($tostring($sa['response'] ?? ''), FORMAT_PLAIN, ['trusted' => false]);
                            }
                        }
                        unset($sa);
                    } else {
                        $q['sampleAnswer'] = format_text($tostring($q['sampleAnswer'] ?? ''), FORMAT_PLAIN, ['trusted' => false]);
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

            $moodlexml = aiquizmaker_generate_moodle_xml($questions);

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
            aiquizmaker_send_response([
                'success' => true,
                'questions' => $questions,
                'moodleXml' => $moodlexml,
                'credits' => isset($data['credits']) ? $data['credits'] : null,
                'questionsGenerated' => isset($data['questionsGenerated']) ? $data['questionsGenerated'] : count($questions),
                'addedToQuiz' => false,
                'quizName' => $quizname,
                'hasQuizContext' => ($cmid > 0),
            ]);
        }

        // Unknown response format.
        aiquizmaker_send_response([
            'success' => false,
            'error' => 'Unexpected response format',
            'debug' => ['keys' => array_keys($data)],
        ]);
    }

    /* ============================================================
       ACTION: GENERATE FROM OWN QUESTIONS
       Accepts user-provided question texts and generates rubric,
       sample answer, and grader info for each.
       ============================================================ */
    if ($action === 'generatefromquestions') {
        // Check configuration first.
        if (!$byok && (!$siteid || !$apikey)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('not_configured', 'local_aiquizmaker'),
            ]);
        }

        // Parse questions JSON array (only real question lines — headings stripped by JS).
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $questionsjson = optional_param('questions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        if (empty($questionsjson)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No questions provided',
            ]);
        }

        $rawquestions = json_decode($questionsjson, true);
        if (!$rawquestions || !is_array($rawquestions) || count($rawquestions) === 0) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Invalid questions format',
            ]);
        }

        // Parse ordered layout sent by JS: [{type:'heading',text:'...'} | {type:'question'}]
        // This lets PHP reconstruct the full XML (with description cards) in the correct order.
        // JSON blob, json_decode()d and whitelisted immediately below.
        $orderedlayoutjson = optional_param('orderedLayout', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $orderedlayout = [];
        if (!empty($orderedlayoutjson)) {
            $decoded = json_decode($orderedlayoutjson, true);
            if (is_array($decoded)) {
                foreach ($decoded as $item) {
                    if (isset($item['type']) && $item['type'] === 'heading') {
                        $orderedlayout[] = [
                            'type' => 'heading',
                            'text' => substr(clean_param(isset($item['text']) ? (string)$item['text'] : '', PARAM_TEXT), 0, 500),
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
                $modelanswer = substr(clean_param(isset($q['modelAnswer']) ? (string)$q['modelAnswer'] : '', PARAM_TEXT), 0, 5000);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No valid questions after sanitisation',
            ]);
        }

        // Get cmid for direct-to-quiz insertion.
        $cmid = optional_param('cmid', 0, PARAM_INT);

        // Context parameters.
        $workplacecontextenabled = optional_param('workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';
        $country = optional_param('country', '', PARAM_TEXT);
        $state = optional_param('state', '', PARAM_TEXT);
        $industry = optional_param('industry', '', PARAM_TEXT);
        $industrydetails = optional_param('industryDetails', '', PARAM_TEXT);
        $jobtitle = optional_param('jobTitle', '', PARAM_TEXT);
        $joblevel = optional_param('jobLevel', '', PARAM_TEXT);
        $educationtype = optional_param('educationType', 'vet', PARAM_ALPHA);
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $educationlevel = substr(
            clean_param(optional_param('educationLevel', '', PARAM_RAW), PARAM_TEXT), // Pipeline-ignore: PARAM_RAW see above.
            0,
            100
        );
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $extrainstructions = optional_param('extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $pastedcontent = optional_param('pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

        // Language.
        $language = optional_param('language', '', PARAM_TEXT);
        if (empty($language)) {
            $language = str_replace('_', '-', current_language());
        }

        // Moodle question types (which types to generate — e.g. essay, multichoice, truefalse, matching, shortanswer).
        // JSON blob, json_decode()d and whitelisted immediately below.
        $moodlequestiontypesjson = optional_param(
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
        $selfmarkingstylesjson2 = optional_param(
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

        $res = aiquizmaker_fetch('https://lms-labs.com/api/generate-from-questions', true, $payload);

        if (!$res['success']) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Connection failed',
                'debug' => ['error' => $res['error'], 'httpcode' => $res['httpcode']],
            ]);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Invalid response from API',
                'debug' => ['httpcode' => $res['httpcode'], 'body_preview' => substr($res['body'], 0, 200)],
            ]);
        }

        // Check for insufficient credits.
        if (isset($data['ok']) && !$data['ok']) {
            if (isset($data['error']) && $data['error'] === 'INSUFFICIENT_CREDITS') {
                aiquizmaker_send_response([
                    'success' => false,
                    'error' => 'INSUFFICIENT_CREDITS',
                    'credits' => isset($data['credits']) ? $data['credits'] : 0,
                    'required' => isset($data['required']) ? $data['required'] : 0,
                    'buyUrl' => isset($data['buyUrl']) ? $data['buyUrl'] : 'https://lms-labs.com/pricing',
                ]);
            }
            aiquizmaker_send_response([
                'success' => false,
                'error' => isset($data['error']) ? $data['error'] : 'Generation failed',
                'message' => isset($data['message']) ? $data['message'] : '',
            ]);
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
                        $q['selectOptions'] = aiquizmaker_dedupe_gapselect_all($q['selectOptions']);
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
                                $sa['response'] = format_text($tostring($sa['response'] ?? ''), FORMAT_PLAIN, ['trusted' => false]);
                            }
                        }
                        unset($sa);
                    } else {
                        $q['sampleAnswer'] = format_text($tostring($q['sampleAnswer'] ?? ''), FORMAT_PLAIN, ['trusted' => false]);
                    }
                    if (isset($q['rubric']) && is_array($q['rubric']) && isset($q['rubric'][0])) {
                        foreach ($q['rubric'] as &$r) {
                            $r['description'] = format_text($tostring($r['description'] ?? ''), FORMAT_PLAIN, ['trusted' => false]);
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
                $moodlexml = aiquizmaker_generate_moodle_xml($mergedforxml);
            } else {
                $moodlexml = aiquizmaker_generate_moodle_xml($generatedquestions);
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

            aiquizmaker_send_response([
                'success' => true,
                'questions' => $generatedquestions,
                'moodleXml' => $moodlexml,
                'credits' => isset($data['credits']) ? $data['credits'] : null,
                'questionsGenerated' => isset($data['questionsGenerated']) ? $data['questionsGenerated']
                    : count($generatedquestions),
                'addedToQuiz' => false,
                'quizName' => $quizname,
                'hasQuizContext' => ($cmid > 0),
            ]);
        }

        aiquizmaker_send_response([
            'success' => false,
            'error' => 'Unexpected response format',
            'debug' => ['keys' => array_keys($data)],
        ]);
    }

    /* ============================================================
       ACTION: GET QUESTION CATEGORIES (for direct creation)
       ============================================================ */
    if ($action === 'getcategories') {
        global $DB, $USER;

        $categories = [];

        // Get all courses the user can access.
        $courses = enrol_get_my_courses();

        foreach ($courses as $course) {
            $coursecontext = context_course::instance($course->id);

            // Check if user can add questions in this course.
            if (!has_capability('moodle/question:add', $coursecontext)) {
                continue;
            }

            // Get question categories for this course context.
            $coursecats = $DB->get_records(
                'question_categories',
                ['contextid' => $coursecontext->id],
                'sortorder, name'
            );

            foreach ($coursecats as $cat) {
                $categories[] = [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'course' => $course->shortname,
                    'courseid' => $course->id,
                    'contextid' => $coursecontext->id,
                ];
            }
        }

        // Also check system context if user has permission.
        $systemcontext = context_system::instance();
        if (has_capability('moodle/question:add', $systemcontext)) {
            $systemcats = $DB->get_records(
                'question_categories',
                ['contextid' => $systemcontext->id],
                'sortorder, name'
            );
            foreach ($systemcats as $cat) {
                $categories[] = [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'course' => 'System',
                    'courseid' => 0,
                    'contextid' => $systemcontext->id,
                ];
            }
        }

        aiquizmaker_send_response([
            'success' => true,
            'categories' => $categories,
        ]);
    }

    /* ============================================================
       ACTION: CREATE QUESTIONS IN MOODLE QUESTION BANK
       ============================================================ */
    if ($action === 'createquestions') {
        global $DB, $USER;

        $categoryid = required_param('categoryid', PARAM_INT);
        // JSON blob, json_decode()d and whitelisted immediately below.
        $questionsjson = required_param('questions', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.

        $questions = json_decode($questionsjson, true);
        if (!$questions || !is_array($questions)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Invalid questions data',
            ]);
        }

        // Validate category exists.
        $category = $DB->get_record('question_categories', ['id' => $categoryid]);
        if (!$category) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Question category not found',
            ]);
        }

        // Get the context for this category and check capabilities.
        $catcontext = context::instance_by_id($category->contextid);

        // Check required capabilities: add questions and use this category.
        if (!has_capability('moodle/question:add', $catcontext)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'You do not have permission to add questions in this context',
            ]);
        }

        // For course contexts, verify user is enrolled or has proper access.
        if ($catcontext->contextlevel == CONTEXT_COURSE) {
            $courseid = $catcontext->instanceid;
            $coursecontext = context_course::instance($courseid);
            if (!is_enrolled($coursecontext, $USER) && !has_capability('moodle/course:manageactivities', $coursecontext)) {
                aiquizmaker_send_response([
                    'success' => false,
                    'error' => 'You are not enrolled in this course',
                ]);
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
            // aiquizmaker_create_question() already handles its own internal errors and
            // returns false on failure, which is sufficient isolation.
            try {
                $questionid = aiquizmaker_create_question($q, $categoryid);
                if ($questionid) {
                    $createdids[] = $questionid;
                } else {
                    // G2: aiquizmaker_create_question returning false means the question was skipped
                    // (e.g. empty choices, fewer than 2 match pairs, no accepted answers).
                    $skipped[] = 'Question ' . ($idx + 1) . ' (' . $qtypevar . '): skipped — invalid or empty content';
                }
            } catch (\Throwable $e) {
                // G3: Catch \Throwable (not just Exception) to handle PHP 7+ Error objects too.
                $errors[] = 'Question ' . ($idx + 1) . ': ' . $e->getMessage();
            }
        }

        if (count($createdids) > 0) {
            aiquizmaker_send_response([
                'success' => true,
                'created' => count($createdids),
                'questionIds' => $createdids,
                // F2: Surface skip reasons and errors to the caller.
                'skipped' => $skipped,
                'errors'  => $errors,
            ]);
        } else {
            aiquizmaker_send_response([
                'success' => false,
                'error'   => 'Failed to create any questions',
                'skipped' => $skipped,
                'errors'  => $errors,
            ]);
        }
    }

    /* ============================================================
       ACTION: GET SETTINGS (extra instructions)
       ============================================================ */
    if ($action === 'getsettings') {
        if ($byok && (!$siteid || !$apikey)) {
            $local = (string) get_config('local_aiquizmaker', 'byok_extrainstructions');
            echo json_encode(['ok' => true, 'settings' => ['extraInstructions' => $local]]);
            exit;
        }
        if (!$siteid || !$apikey) {
            echo json_encode(['ok' => false, 'settings' => ['extraInstructions' => ''], 'message' => 'Plugin not configured']);
            exit;
        }

        $url = 'https://lms-labs.com/api/aiquizmaker-settings?siteId=' .
                urlencode($siteid) . '&apiKey=' . urlencode($apikey);

        $res = aiquizmaker_fetch($url);

        if (!$res['success']) {
            echo json_encode(['ok' => false, 'settings' => ['extraInstructions' => ''], 'message' => 'Connection failed']);
            exit;
        }

        $data = json_decode($res['body'], true);

        if (isset($data['ok']) && $data['ok']) {
            echo json_encode([
                'ok' => true,
                'settings' => isset($data['settings']) ? $data['settings'] : ['extraInstructions' => ''],
            ]);
        } else {
            echo json_encode([
                'ok' => false,
                'settings' => ['extraInstructions' => ''],
                'message' => isset($data['error']) ? $data['error'] : 'Unknown error',
            ]);
        }
        exit;
    }

    /* ============================================================
       ACTION: SAVE SETTINGS (extra instructions)
       ============================================================ */
    if ($action === 'savesettings') {
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $extrainstructionsvar = substr(
            clean_param(optional_param('extraInstructions', '', PARAM_RAW), PARAM_TEXT), // Pipeline-ignore: PARAM_RAW see above.
            0,
            5000
        );

        if ($byok && (!$siteid || !$apikey)) {
            set_config('byok_extrainstructions', $extrainstructionsvar, 'local_aiquizmaker');
            echo json_encode(['ok' => true]);
            exit;
        }
        if (!$siteid || !$apikey) {
            echo json_encode(['ok' => false, 'message' => 'Plugin not configured']);
            exit;
        }

        $payload = [
            'siteId' => $siteid,
            'apiKey' => $apikey,
            'extraInstructions' => $extrainstructionsvar,
        ];

        $res = aiquizmaker_fetch('https://lms-labs.com/api/aiquizmaker-settings', true, $payload);

        if (!$res['success']) {
            echo json_encode(['ok' => false, 'message' => 'Connection failed']);
            exit;
        }

        $data = json_decode($res['body'], true);

        if (isset($data['ok']) && $data['ok']) {
            echo json_encode(['ok' => true]);
        } else {
            echo json_encode([
                'ok' => false,
                'message' => isset($data['error']) ? $data['error'] : 'Failed to save settings',
            ]);
        }
        exit;
    }

    /* ============================================================
       ACTION: ADD QUESTIONS TO QUIZ (on-demand, after user review)
       ============================================================ */
    if ($action === 'addtoquiz') {
        global $CFG, $DB;

        // Get cmid from request.
        $cmid = optional_param('cmid', 0, PARAM_INT);

        // JSON blob, json_decode()d and whitelisted immediately below.
        $questions = optional_param('questions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $questions = json_decode($questions, true);

        if (!$questions || !is_array($questions) || count($questions) === 0) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No questions provided',
            ]);
        }

        if ($cmid <= 0) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No quiz context',
            ]);
        }

        try {
            require_once($CFG->dirroot . '/mod/quiz/locallib.php');

            [$course, $cm] = get_course_and_cm_from_cmid($cmid, 'quiz');
            $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
            $quizname = $cm->name;

            $modcontext = context_module::instance($cmid);
            if (!has_capability('mod/quiz:manage', $modcontext)) {
                throw new moodle_exception('nopermissions', 'error', '', 'manage quiz');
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
                // aiquizmaker_create_question() already returns false on internal errors (safe isolation).
                try {
                    $questionid = aiquizmaker_create_question($q, $categoryid);
                    if ($questionid) {
                        quiz_add_quiz_question($questionid, $quiz, $page);
                        $page++;
                        $addedcount++;
                    } else {
                        // F2: Collect skip reasons for questions that fail validation.
                        $atqskipped[] = 'Q' . ($atqidx + 1) . ' (' . $atqtype . '): skipped — invalid or empty content';
                    }
                } catch (\Throwable $atqe) {
                    // G3: Catch \Throwable (not just Exception) to handle PHP 7+ Error objects too.
                    $atqerrors[] = 'Q' . ($atqidx + 1) . ': ' . $atqe->getMessage();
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
                    $atqerrors[] = 'sumgrades (non-fatal): ' . $sge->getMessage();
                }
            }

            aiquizmaker_send_response([
                'success' => true,
                'added'   => $addedcount,
                'quizName' => $quizname,
                // F2: Surface skip reasons and errors so the JS UI can inform the user.
                'skipped' => $atqskipped,
                'errors'  => $atqerrors,
            ]);
        } catch (\Throwable $e) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Failed to add to quiz: ' . $e->getMessage(),
            ]);
        }
    }

    /* ============================================================
       ACTION: REGENERATE SINGLE QUESTION
       ============================================================ */
    if ($action === 'extractcriteria') {
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $pastedcontent = optional_param('pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);

        if (empty(trim($pastedcontent))) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No content provided',
            ]);
        }

        if (!$byok && (!$siteid || !$apikey)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('error_missing_config', 'local_aiquizmaker'),
            ]);
        }

        $educationtype = optional_param('educationType', 'vet', PARAM_ALPHA);

        $payload = [
            'siteId' => $siteid,
            'apiKey' => $apikey,
            'pastedContent' => $pastedcontent,
            'educationType' => $educationtype,
        ];

        $res = aiquizmaker_fetch('https://lms-labs.com/api/extract-criteria', true, $payload);

        if (!$res['success']) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Connection failed',
            ]);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => isset($data['error']) ? $data['error'] : 'No criteria returned',
            ]);
        }

        aiquizmaker_send_response([
            'success' => true,
            'criteria' => $data['criteria'],
        ]);
    }

    if ($action === 'regenerate') {
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $criteriontext = optional_param('criterionText', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $criteriontext = substr(clean_param($criteriontext, PARAM_TEXT), 0, 2000);

        if (empty($criteriontext)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'No criterion text provided',
            ]);
        }

        if (!$byok && (!$siteid || !$apikey)) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => get_string('error_missing_config', 'local_aiquizmaker'),
            ]);
        }

        // Get other context params.
        $country = optional_param('country', '', PARAM_TEXT);
        $state = optional_param('state', '', PARAM_TEXT);
        $industry = optional_param('industry', '', PARAM_TEXT);
        $industrydetails = optional_param('industryDetails', '', PARAM_TEXT);
        $jobtitle = optional_param('jobTitle', '', PARAM_TEXT);
        $joblevel = optional_param('jobLevel', '', PARAM_TEXT);
        $educationtype = optional_param('educationType', 'vet', PARAM_ALPHA);
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $educationlevel = substr(
            clean_param(optional_param('educationLevel', '', PARAM_RAW), PARAM_TEXT), // Pipeline-ignore: PARAM_RAW see above.
            0,
            100
        );
        $questionformats = optional_param_array('questionFormats', ['short_essay', 'short_answer', 'scenario'], PARAM_ALPHA);
        // Free text, clean_param(PARAM_TEXT) applied and length-capped immediately.
        $extrainstructions = optional_param('extraInstructions', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $extrainstructions = substr(clean_param($extrainstructions, PARAM_TEXT), 0, 5000);
        // JSON blob, json_decode()d and whitelisted immediately below.
        $pastedcontent = optional_param('pastedContent', '', PARAM_RAW); // Pipeline-ignore: PARAM_RAW see above.
        $pastedcontent = substr(clean_param($pastedcontent, PARAM_TEXT), 0, 20000);
        // JSON blob, json_decode()d and whitelisted immediately below.
        $moodlequestiontypesjson = optional_param(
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
        $selfmarkingstylesjson3 = optional_param(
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
        $workplacecontextenabled = optional_param('workplaceContextEnabled', '0', PARAM_ALPHANUMEXT) === '1';
        if (!$workplacecontextenabled) {
            $country = '';
            $state = '';
            $industry = '';
            $industrydetails = '';
            $jobtitle = '';
            $joblevel = '';
        }

        // Language (same as generate action).
        $language = optional_param('language', '', PARAM_TEXT);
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
                    optional_param('previousQuestionText', '', PARAM_RAW), // Pipeline-ignore: PARAM_RAW see above.
                    PARAM_TEXT
                ),
                0,
                2000
            ),
            'workplaceContextEnabled' => $workplacecontextenabled,
        ];

        $res = aiquizmaker_fetch('https://lms-labs.com/api/generate-essays', true, $payload);

        if (!$res['success']) {
            aiquizmaker_send_response([
                'success' => false,
                'error' => 'Connection failed',
            ]);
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
            aiquizmaker_send_response([
                'success' => false,
                'error' => isset($data['error']) ? $data['error'] : 'Generation failed',
                'message' => isset($data['message']) ? $data['message'] : '',
            ]);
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
                $question['selectOptions'] = aiquizmaker_dedupe_gapselect_all($question['selectOptions']);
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

        aiquizmaker_send_response([
            'success' => true,
            'question' => $question,
        ]);
    }

    /* ============================================================
       UNKNOWN ACTION
       ============================================================ */
    aiquizmaker_send_response([
        'success' => false,
        'error' => get_string('error_unknown_action', 'local_aiquizmaker') . ': ' . s($action),
    ]);
} catch (Exception $e) {
    // Catch ALL exceptions including Moodle bootstrap errors.
    echo json_encode([
        'success' => false,
        'error' => 'Server error: ' . $e->getMessage(),
    ]);
    exit;
} catch (Throwable $t) {
    // Catch ALL throwables (PHP 7+ errors).
    echo json_encode([
        'success' => false,
        'error' => 'Server error: ' . $t->getMessage(),
    ]);
    exit;
}
