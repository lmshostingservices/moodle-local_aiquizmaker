# Changelog - AI Quiz Maker Local Plugin

All notable changes to this plugin will be documented in this file.

## [3.18.0] - 2026-12-12

### Fixed
- Editing teachers can now open AI Quiz Maker in their courses. The `local/aiquizmaker:use` capability is now defined at course level and checked in the course or quiz the tool is opened from, instead of in the system context, where course roles never applied.
- Saving to the question bank on Moodle 5.0 and later now lists the categories of the course's question banks (shared question banks and each quiz's own bank). Moodle creates the course's shared bank and default category when needed, as it does when a teacher first opens the question bank.
- The "missing configuration" message now shows its text instead of a placeholder.

### Changed
- The page now talks to Moodle through external functions (`db/services.php`, `classes/external/`) called with `core/ajax`, instead of the old `ajax.php` endpoint. Each function checks the teacher's capability in the course or quiz.
- The tool page is rendered from Mustache templates. Styles are loaded by Moodle only (no second copy of `styles.css`), so the select arrows show.
- All text on the page, in messages and in the settings is now in the language file, so it can be translated.
- No link to buy credits is shown inside Moodle. When credits run out, the teacher is asked to contact the site administrator.
- A new "AI Quiz Maker" link in the course's More menu.
- Requires Moodle 4.4 or later (tested on Moodle 4.5 and 5.3).

## [3.17.2] - 2026-12-09

### Changed
- Questions are now saved through Moodle's own question import (the same importer as Question bank > Import with a Moodle XML file) instead of being written to the question tables one by one. Each question type now saves its own options, versions and bank entries, so questions behave exactly like imported ones on every Moodle version from 4.0 to 5.3. Questions added to a quiz go through Moodle's quiz API, and the quiz's question category is created by Moodle when needed.
- Questions that are empty or not valid are skipped with a reason, as before.
- README rewritten: it described an older "AI Essay Maker" version.

## [3.17.1] - 2026-12-07

### Changed
- Supports Moodle 5.3. The declared supported range now runs to Moodle 5.3 (tested on 5.3.2), so the plugins overview no longer warns that this plugin does not support the site's Moodle version. Also tidies the code so it passes Moodle's own plugin checks (code style, documentation and build files only; no change to how it works). Nothing to do after upgrading.

## [3.17.0] - 2026-11-26

### Added
- **Bring your own AI key.** When the site has an LMS Labs BYOK licence and AI Connect (local_aiconfig 1.1.0 or later) sets Text to Moodle AI or an own key, Generate from Criteria, Use My Own Questions, Regenerate and Extract Criteria run on the site's own AI. The prompts, question type assignment and response format are a faithful port of the LMS Labs service, checked word for word against the service code. No credits are used, no Client Portal usage is recorded, and the credits badge shows "Your own AI". If the provider fails, the teacher sees the reason and nothing falls back to credits.
- On BYOK sites with no LMS Labs account, the teacher's extra AI instructions are saved on the site.
- Privacy metadata for content sent to the site's own AI provider.

## [3.16.97] - 2026-11-13

### Added
- Works with Client Portal 2.0.1 and later: each LMS Labs AI call made in a client's course, or by a client's people, is reported to the portal with the credits it used, so the site owner can see and invoice each client's usage. The service's own figure is used when its reply gives one; otherwise the plugin's published price. Calls that fail and polled jobs are never counted twice. Nothing changes on sites without Client Portal.

## [3.16.96] - 2026-08-26

### Fixed
- **The navigation gate added in 3.16.95 ran an expensive query on every page.**
  `local_aiquizmaker_extend_navigation()` fires on every page render, and it was calling
  `get_user_capability_course('moodle/question:add')`, which walks every course the user can
  reach — for a site administrator, every course on the site. That cost was paid on every page
  view by every teacher and manager.

  The callback is already handed the current context. Inside a course or an activity — the only
  place the link is any use — `has_capability()` now answers from the access cache with no query
  at all. Above course level there is nothing specific to ask, so `local/aiquizmaker:use` alone
  decides whether the link is offered and `index.php` performs the real authoring check when it
  is followed. `index.php` still uses the broader test, where it runs once on a page the user
  chose to open.

  No change to who can reach the tool.

## [3.16.95] - 2026-08-26

### Fixed - Marketplace pipeline compliance
- **ZIP root folder** is now `aiquizmaker`, not `local_aiquizmaker`. Moodle installs a `local`
  plugin at `local/<name>`, so the archive must carry the type prefix stripped.
- **`BUILD_INFO.json` excluded from the package.** It is a build artefact, not a plugin file.
- **`db/upgrade.php` had no boilerplate at all** - no GPL header, no `@package`, `@copyright` or
  `@license`. Added, along with a docblock for the upgrade function.
- **`PARAM_RAW` audited across `ajax.php`.** `sesskey` now uses `PARAM_ALPHANUMEXT`. Every other
  occurrence is a JSON blob that is `json_decode()`d and whitelisted on the following lines, or
  free text that is `clean_param(PARAM_TEXT)`d and length-capped immediately; each now carries
  the pipeline's `// pipeline-ignore: PARAM_RAW` annotation with its reason. No input handling
  changed except `sesskey`.
- **`function(` spaced to `function (`** throughout `amd/src` and the matching `amd/build`
  copies. Whitespace only; both files still parse and `src` and `build` remain identical.

## [3.16.94] - 2026-08-26

### Fixed
- **Non-editing teachers were shown the AI Quiz Maker tab on every quiz.** Four entry points —
  the quiz settings-navigation tab, the button on the quiz edit page, the site navigation link
  and `index.php` itself — all gated on `local/aiquizmaker:use` in the **system** context and
  nothing else, and `db/access.php` granted that capability to the `teacher` archetype.

  A non-editing teacher is a marking role: no `moodle/question:add`, no `mod/quiz:manage`. So
  the tab opened a question generator whose output they had no right to save anywhere. The
  settings-navigation callback is handed the quiz's own module context and never looked at it.

  Two changes, both needed:
  - `teacher` removed from the `local/aiquizmaker:use` archetypes, so new sites stop handing it
    out. Existing grants are left alone deliberately — a site may have made that choice.
  - Every entry point now also requires an authoring capability **in the context it is acting
    on**: `mod/quiz:manage` for a specific quiz — the same capability `ajax.php` already
    requires before writing a question — or `moodle/question:add` in at least one course when
    the tool is opened standalone. That takes effect immediately on existing sites regardless
    of role data.

  Editing teachers and managers are unaffected: they hold `mod/quiz:manage` on their quizzes
  and `moodle/question:add` in their courses.

## [3.16.47] - 2026-04-02

### Fixed
- **CSS spacing** — Added `margin-top: 20px` to the Question Types section in `styles.css` — fixes missing visual spacing between the VET/Academic Level dropdown and the Question Types checkboxes (tester-reported layout gap).
- **Type distribution (generate-essays)** — Server `countNote` now builds an explicit per-question type plan (`Question 1: TYPE-A, Question 2: TYPE-B, …` round-robin) instead of instructing the AI to distribute types freely. Lean non-essay `userPrompt` and `moodleTypesSection` bullet updated to use the same MANDATORY plan. Eliminates the remaining cases where GPT-4 still produced 80–100% of one type despite the v3.16.46 count instruction.
- **Regenerate DO-NOT-REUSE** — JS now sends `previousQuestionText` in both criteria and ownquestions modes; `ajax.php` forwards it to the Node.js server; `generate-essays` and `generate-from-questions` inject a `DO NOT REUSE` block when `previousQuestionText` is supplied, preventing the AI from merely tweaking the previous question on regenerate. `version.php` → `202604020047`.

## [3.16.46] - 2026-04-02

### Fixed
- **BUG-AQM-TYPE-DISTRIBUTION** — When 2+ question types were selected, GPT-4 was free to pick any distribution, routinely producing 80–100% of one type. `buildPrompt()` now inserts a MANDATORY count instruction specifying the exact number required per type (`Math.floor(total / typeCount)` with remainder distributed to the first types). `version.php` → `202604020046`.

## [3.16.25] - 2026-03-25

### Fixed
- **Matching questions**: "This part of the question was deleted after the attempt was started." — `$sub->question` corrected to `$sub->questionid` in `qtype_match_subquestions` insert. MySQL non-strict mode had silently stored all subquestions with `questionid=0`, orphaning them from the parent question.

## [3.16.24] - 2026-03-25

### Fixed
- **True/False questions**: Fatal "Table qtype_truefalse does not exist" — table name corrected from `qtype_truefalse` to `question_truefalse`.

## [3.16.16] - 2026-03-25

### Changed
- **RENAME: local_essaymaker → local_aiquizmaker**. Plugin folder, component name, capabilities, AMD modules, lang strings, and CSS classes all renamed.

> **UPGRADE NOTE for v3.16.15 and below:**
> If your Moodle site has this plugin installed in `local/essaymaker/`, you must rename that folder to `local/aiquizmaker/` on your server before running the Moodle upgrade. Otherwise Moodle will throw:
> `Plugin "local_aiquizmaker" is installed in incorrect location "$CFG->dirroot/local/essaymaker"`
>
> **Option A (recommended):** Rename `local/essaymaker` → `local/aiquizmaker` on the server, then copy the new ZIP files over, then visit `/admin/index.php`.
> **Option B:** Uninstall `local_essaymaker` via Site Administration → Plugins overview, delete the folder, then install this ZIP fresh (re-enter API key after install).

## [3.14.0] - 2026-01-02

### Added
- **Editable Marking Criteria**: Teachers can now add, edit, and remove marking criteria directly in the question edit modal
- Each criterion can have 1-5 marks assigned via dropdown selector
- Total marks badge updates dynamically as criteria are modified
- At least one criterion with description is required (validation enforced)
- Enhanced modal UI with wider layout for better editing experience

### Changed
- Question edit modal now shows all rubric controls in a clean card layout
- Dark mode support for enhanced rubric editing interface
- Save confirmation now shows total marks

## [3.13.1] - 2025-01-01

### Fixed
- Add to Quiz now correctly reads cmid parameter

## [3.12.2] - 2025-12-22

### Changed
- Added official Moodle 5.x compatibility declaration (`$plugin->supported = [400, 500]`)



## [3.12.0] - 2025-12-20

### Changed
- Migrated to centralized download architecture
- Updated versioned ZIP filename

## [3.0.0] - 2025-12-01

### Added
- Enhanced essay generation
- Multiple essay styles
- Citation support
- Rubric-based grading

## [1.0.0] - 2025-06-01

### Added
- Initial release
- AI-powered essay generation
- Moodle 4.0+ compatibility
