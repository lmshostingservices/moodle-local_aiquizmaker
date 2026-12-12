# AI Quiz Maker

## Summary

AI Quiz Maker writes quiz questions mapped to your learning outcomes or unit criteria, then saves them straight into a Moodle quiz or question bank.

## Description

Teachers open AI Quiz Maker from a course or from a quiz's settings menu, describe what the questions should assess, and review the questions before saving them. Nothing is saved until the teacher chooses to.

Three ways to start:

- **Generate from Criteria.** Enter the criteria or learning outcomes to assess (or paste a unit of competency or course material and press **Extract Criteria**), choose how many questions each criterion needs, the question types and the level.
- **Use My Own Questions.** Paste questions you already have. The plugin rewrites each one in the question types you select, with marking guides and feedback. A helper builds a prompt you can use in another AI tool to draft questions first.
- **Regenerate** any single question you don't like.

Question types: essay (with a marking rubric and a model answer for the grader), multiple choice, true/false, matching, select missing words and short answer. Optional section headings are added as description items.

Levels: Australian VET (Certificate I to Advanced Diploma) with workplace scenarios for the industry and job role you choose, or academic (undergraduate to doctoral).

When the questions are ready, a teacher can:

- add them to the quiz they started from,
- save them to any question bank category they can add questions to,
- download them as Moodle XML, or
- download a spreadsheet that maps each question to the criterion it assesses.

Questions are saved through Moodle's own question import, exactly as if the teacher had imported the XML file, so every question is a normal Moodle question that can be edited, previewed and reused.

## Requirements

- Moodle 4.4 to 5.3.
- An LMS Labs account (Site ID and API key from [lms-labs.com](https://lms-labs.com)). Each generated question uses LMS Labs credits.
- Or, with an LMS Labs Bring your own AI licence and AI Connect (`local_aiconfig` 1.1.0 or later), questions are written by the AI provider set up in Moodle's AI settings, with no credits used.

## Installation

1. Site administration > Plugins > Install plugins, and upload the ZIP. Or copy the folder to `local/aiquizmaker`.
2. Finish the upgrade.
3. Site administration > Plugins > Local plugins > AI Quiz Maker: enter the Site ID and API key. If AI Connect is installed, set them there once for all LMS Labs plugins.

## Who can use it

People with `local/aiquizmaker:use` in the course (given to editing teachers and managers by default) who can also add questions there. Adding to a quiz also needs `mod/quiz:manage` in that quiz. The tool is opened from the course's **More** menu, from a quiz's settings menu, or from the quiz's Questions page. On Moodle 5.0 and later, questions are saved to the course's question banks (Moodle creates the course's shared bank if it does not exist yet).

## Credits

Each question generated through the LMS Labs service uses LMS Labs credits from the site's account. When the site runs out, the teacher sees a message asking them to contact the site administrator. Credits are managed by the administrator outside Moodle.

## Privacy

The plugin stores no personal data. To write questions it sends the criteria, industry, job role and any pasted content to the LMS Labs AI service at lms-labs.com (or to the site's own AI provider when Bring your own AI is on). No learner data is sent.

## Documentation and support

- Documentation: https://lms-labs.com/docs/ai-quiz-maker
- Issues: https://github.com/lmshostingservices/moodle-local_aiquizmaker/issues
- Email: support@lmshostingservices.com

## Licence

GNU GPL v3 or later. See LICENSE.

LMS Labs is the plugin division of LMS Hosting Services. Moodle™ is a registered trademark of Moodle Pty Ltd.
