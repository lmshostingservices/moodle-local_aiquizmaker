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
 * Helper functions for the AI Quiz Maker actions (question XML, question bank saving, AI service calls).
 *
 * @package    local_aiquizmaker
 * @copyright  2025 LMS Labs
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * The LMS Labs Site ID and API key: AI Connect (local_aiconfig) first, then this plugin's settings.
 *
 * @return array [siteid, apikey]
 */
function local_aiquizmaker_credentials(): array {
    global $CFG;
    $aiconfiglib = $CFG->dirroot . '/local/aiconfig/lib.php';
    if (file_exists($aiconfiglib)) {
        require_once($aiconfiglib);
    }
    $siteid = '';
    $apikey = '';
    if (function_exists('local_aiconfig_get_siteid')) {
        $siteid = trim(local_aiconfig_get_siteid() ?? '');
    }
    if (function_exists('local_aiconfig_get_apikey')) {
        $apikey = trim(local_aiconfig_get_apikey() ?? '');
    }
    if (empty($siteid)) {
        $siteid = trim(get_config('local_aiquizmaker', 'siteid') ?? '');
    }
    if (empty($apikey)) {
        $apikey = trim(get_config('local_aiquizmaker', 'apikey') ?? '');
    }
    return [$siteid, $apikey];
}

/**
 * "1 mark" or "N marks".
 *
 * @param int $marks
 * @return string
 */
function local_aiquizmaker_marks_text(int $marks): string {
    return get_string($marks === 1 ? 'xml_mark' : 'xml_marks', 'local_aiquizmaker', $marks);
}

/**
 * Aiquizmaker fetch.
 *
 * @param string $url
 * @param bool $post
 * @param mixed|null $payload
 */
function local_aiquizmaker_fetch($url, $post = false, $payload = null) {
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
            'error' => $error ? $error : get_string('err_connection', 'local_aiquizmaker'),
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
 * Format structured sample answer for XML output.
 *
 * @param mixed $sampleanswer The sample answer (string or array format).
 * @param array $rubric The rubric array for reference.
 * @return string Formatted HTML for the sample answer (for XML CDATA).
 */
function local_aiquizmaker_format_sample_answer_xml($sampleanswer, $rubric = []) {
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
            $marktext = local_aiquizmaker_marks_text($marks);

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

    return '<p><em>' . get_string('no_sample_answer', 'local_aiquizmaker') . '</em></p>';
}

/**
 * Escape text for use inside CDATA sections.
 *
 * @param string $text
 * @return string
 */
function local_aiquizmaker_cdata(string $text): string {
    return '<![CDATA[' . str_replace(']]>', ']]]]><![CDATA[>', $text) . ']]>';
}

/**
 * Safely build a short question name for XML (max 80 chars, XML-encoded for use in <name><text>).
 *
 * @param string $text
 * @return string
 */
function local_aiquizmaker_shortname(string $text): string {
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
function local_aiquizmaker_dedupe_gapselect_group($group): array {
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
 * Apply local_aiquizmaker_dedupe_gapselect_group() to every group in a selectOptions array.
 * Used at every codepath that handles AI-returned gapselect data (criteria mode,
 * generate-from-questions mode, regenerate mode, and as a final defence in the DB
 * writer and the XML writer).
 *
 * @param array $selectoptions
 * @return array
 */
function local_aiquizmaker_dedupe_gapselect_all(array $selectoptions): array {
    $out = [];
    foreach ($selectoptions as $group) {
        $out[] = local_aiquizmaker_dedupe_gapselect_group($group);
    }
    return $out;
}

/**
 * Moodle XML for one question, using the same blocks as the XML download.
 *
 * @param array $q The question.
 * @return string The question element.
 */
function local_aiquizmaker_question_xml(array $q): string {
    switch ($q['moodleQuestionType'] ?? 'essay') {
        case 'description':
            return local_aiquizmaker_xml_description_block($q);
        case 'multichoice':
            return local_aiquizmaker_xml_multichoice_block($q);
        case 'truefalse':
            return local_aiquizmaker_xml_truefalse_block($q);
        case 'matching':
            return local_aiquizmaker_xml_matching_block($q);
        case 'gapselect':
            return local_aiquizmaker_xml_gapselect_block($q);
        case 'shortanswer':
            return local_aiquizmaker_xml_shortanswer_block($q);
        default:
            return local_aiquizmaker_xml_essay_block($q);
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
function local_aiquizmaker_create_question(array $q, int $categoryid) {
    global $CFG, $DB, $COURSE;
    require_once($CFG->dirroot . '/question/format.php');
    require_once($CFG->dirroot . '/question/format/xml/format.php');

    $category = $DB->get_record('question_categories', ['id' => $categoryid], '*', MUST_EXIST);
    $questionxml = local_aiquizmaker_question_xml($q);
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
function local_aiquizmaker_xml_essay_block(array $q): string {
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
                $marktext = local_aiquizmaker_marks_text($marks);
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

    $shortname   = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($rawquestion);
    $markingtext = get_string($totalmarks === 1 ? 'xml_mark_total' : 'xml_marks_total', 'local_aiquizmaker', $totalmarks);
    $samplehtml  = local_aiquizmaker_format_sample_answer_xml($rawsample, $rubric);

    $xml  = '  <question type="essay">' . "\n";
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html">' . "\n";
    $xml .= '      <text><![CDATA[<p>' . nl2br($questiontext) . '</p>' . "\n";
    $xml .= '<p><strong>' . get_string('xml_marking_criteria', 'local_aiquizmaker', $markingtext) . '</strong></p>' . "\n";
    $xml .= '<ul>' . "\n" . $rubrichtml . '</ul>]]></text>' . "\n";
    $xml .= '    </questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html">' . "\n";
    $xml .= '      <text><![CDATA[<p><strong>'
        . get_string('xml_sample_answer', 'local_aiquizmaker')
        . '</strong></p>'
        . $samplehtml
        . ']]></text>'
        . "\n";
    $xml .= '    </generalfeedback>' . "\n";
    $xml .= '    <defaultgrade>' . $totalmarks . '</defaultgrade>' . "\n";
    $xml .= '    <responseformat>editor</responseformat>' . "\n";
    $xml .= '    <responserequired>1</responserequired>' . "\n";
    $xml .= '    <responsefieldlines>15</responsefieldlines>' . "\n";
    $xml .= '    <graderinfo format="html">' . "\n";
    $xml .= '      <text><![CDATA[<p><strong>'
        . get_string('xml_criteria_reference', 'local_aiquizmaker')
        . '</strong> '
        . $criteriaref
        . '</p>'
        . "\n";
    $xml .= '<p><strong>'
        . get_string('xml_rubric', 'local_aiquizmaker')
        . '</strong></p><ul>'
        . "\n"
        . $graderrubric
        . '</ul>'
        . "\n";
    $xml .= '<p><strong>'
        . get_string('xml_sample_answer', 'local_aiquizmaker')
        . '</strong></p>'
        . $samplehtml
        . ']]></text>'
        . "\n";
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
function local_aiquizmaker_xml_multichoice_block(array $q): string {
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

    $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($questiontext);
    /* BUG-QM-CRITERIA-QTEXT-XML (MCQ): criteriaReference must not be injected into
       XML question text — students see question text in quizzes. Criteria is teacher
       metadata only; remove injection so exported XML is clean. */
    $qtextbody = '<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>';
    $xml  = '  <question type="multichoice">' . "\n";
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html"><text>' . local_aiquizmaker_cdata($qtextbody) . '</text></questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html"><text>'
        . local_aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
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
        $xml .= '      <text>' . local_aiquizmaker_cdata($choicetext) . '</text>' . "\n";
        $xml .= '      <feedback format="html"><text>' . local_aiquizmaker_cdata($choicefeedback) . '</text></feedback>' . "\n";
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
function local_aiquizmaker_xml_truefalse_block(array $q): string {
    $questiontext  = isset($q['questionText']) ? $q['questionText'] : '';
    $correctanswer = !empty($q['correctAnswer']);
    $truefeedback  = isset($q['trueAnswerFeedback']) ? $q['trueAnswerFeedback'] : '';
    $falsefeedback = isset($q['falseAnswerFeedback']) ? $q['falseAnswerFeedback'] : '';
    $explanation   = isset($q['explanation']) ? $q['explanation'] : '';

    $shortname    = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($questiontext);
    $truefraction  = $correctanswer ? '100' : '0';
    $falsefraction = $correctanswer ? '0' : '100';

    $xml  = '  <question type="truefalse">' . "\n";
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html"><text>'
        . local_aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html"><text>'
        . local_aiquizmaker_cdata($explanation ? '<p>' . nl2br(htmlspecialchars($explanation)) . '</p>' : '')
        . '</text></generalfeedback>' . "\n";
    $xml .= '    <defaultgrade>1</defaultgrade>' . "\n";
    $xml .= '    <penalty>1</penalty>' . "\n";
    // D1: Moodle XML importer is case-sensitive for T/F answer text — must be lowercase 'true'/'false'.
    // I1: Use format="moodle_auto_format" to match what Moodle's own exporter writes.
    $xml .= '    <answer fraction="' . $truefraction . '" format="moodle_auto_format">' . "\n";
    $xml .= '      <text>true</text>' . "\n";
    // D2-style: truefeedback is plain text — pass to CDATA without htmlspecialchars to avoid double-encoding.
    $xml .= '      <feedback format="html"><text>' . local_aiquizmaker_cdata($truefeedback) . '</text></feedback>' . "\n";
    $xml .= '    </answer>' . "\n";
    $xml .= '    <answer fraction="' . $falsefraction . '" format="moodle_auto_format">' . "\n";
    $xml .= '      <text>false</text>' . "\n";
    $xml .= '      <feedback format="html"><text>' . local_aiquizmaker_cdata($falsefeedback) . '</text></feedback>' . "\n";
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
function local_aiquizmaker_xml_matching_block(array $q): string {
    $questiontext = isset($q['questionText']) ? $q['questionText'] : get_string('xml_matching_default', 'local_aiquizmaker');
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
    $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($questiontext);
    $xml  = '  <question type="match">' . "\n";
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html"><text>'
        . local_aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html"><text>'
        . local_aiquizmaker_cdata($explanation ? '<p>' . nl2br(htmlspecialchars($explanation)) . '</p>' : '')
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
        $xml .= '      <text>' . local_aiquizmaker_cdata($subq) . '</text>' . "\n";
        $xml .= '      <answer><text>' . local_aiquizmaker_cdata($suba) . '</text></answer>' . "\n";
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
function local_aiquizmaker_xml_gapselect_block(array $q): string {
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
    $selectoptions = local_aiquizmaker_dedupe_gapselect_all($selectoptions);

    $shortname    = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($questiontext);
    $numgaps      = $xmlgapcount;
    $defaultgrade = max(1, $numgaps);

    $xml  = '  <question type="gapselect">' . "\n";
    // D8: $shortname from local_aiquizmaker_shortname() already has htmlspecialchars applied — use as-is,
    // do NOT double-encode with another htmlspecialchars call.
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html"><text>'
        . local_aiquizmaker_cdata('<p>' . nl2br(htmlspecialchars($questiontext)) . '</p>') . '</text></questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html"><text>'
        . local_aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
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
function local_aiquizmaker_xml_shortanswer_block(array $q): string {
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

    $shortname = isset($q['_qnum']) ? 'Q' . (int)$q['_qnum'] : local_aiquizmaker_shortname($questiontext);
    $xml  = '  <question type="shortanswer">' . "\n";
    $xml .= '    <name><text>' . $shortname . '</text></name>' . "\n";
    $xml .= '    <questiontext format="html"><text>' . local_aiquizmaker_cdata($qtexthtml) . '</text></questiontext>' . "\n";
    $xml .= '    <generalfeedback format="html"><text>'
        . local_aiquizmaker_cdata($genfeedback ? '<p>' . nl2br(htmlspecialchars($genfeedback)) . '</p>' : '')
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
function local_aiquizmaker_xml_description_block(array $q): string {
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
function local_aiquizmaker_generate_moodle_xml(array $questions): string {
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
                $xml .= local_aiquizmaker_xml_description_block($q);
                break;
            case 'multichoice':
                $xml .= local_aiquizmaker_xml_multichoice_block($q);
                break;
            case 'truefalse':
                $xml .= local_aiquizmaker_xml_truefalse_block($q);
                break;
            case 'matching':
                $xml .= local_aiquizmaker_xml_matching_block($q);
                break;
            case 'gapselect':
                $xml .= local_aiquizmaker_xml_gapselect_block($q);
                break;
            case 'shortanswer':
                $xml .= local_aiquizmaker_xml_shortanswer_block($q);
                break;
            case 'essay':
            default:
                $xml .= local_aiquizmaker_xml_essay_block($q);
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
function local_aiquizmaker_get_fallback_industries(): array {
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
