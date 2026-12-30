<?php

/*
 * Page captions (App\Support\OrgType::caption). ":people" and ":person" become candidates and candidate
 * (":People" starts with a capital).
 */

return [

    // Administration
    'branding' => 'Your name, colour and logo on the sign-in pages, the exam screen and result slips. Anything left empty shows as :app.',
    'settings' => 'The rules the whole system follows. Each has a standard value and a range it must stay inside. Every change is recorded in the audit log.',
    // Who signs printed results when the organisation has not named a title of its own
    'signer_title' => 'Head of examinations',
    'signing' => 'Printed on result slips. Only super admins can change them, and they appear only inside the PDFs.',
    'staff' => 'Everyone who signs in at the staff login: exam officers, question authors and reviewers, invigilators and the promotion or interview committee.',
    'staff_new' => 'The person gets a temporary password and chooses their own at first sign-in.',
    'audit' => 'Who did what, and when. Entries are added by the system and cannot be edited or deleted from the app.',

    // Exams
    'categories' => 'A category is a group of staff who sit the same exams, such as a job grade or a cadre. Every exam belongs to one category.',
    'category_name_example' => 'Grade Level 08',
    'category_code_example' => 'GL-08',
    'exams' => 'Set up a promotion or recruitment exam, add its sections and timers, then send it for review.',
    'exam_new' => 'Set the details, the sections and the rules. You choose the questions afterwards.',
    'exam_candidates' => ':category · the eligible list, late additions and seats.',
    'sittings' => 'Each sitting is a date, a venue and a number of seats. The exam takes about :minutes minutes.',
    'blueprint' => 'Each sitting gets its own paper, drawn at random from the :topics below. Say how many questions to draw from each :topic, so every paper has the same shape.',
    'section_questions' => 'Choose the :count questions every :person will answer in this section. Only approved questions are listed.',
    'paper' => ':exam · :count questions · generated :when. :People see these questions shuffled.',

    // Question bank
    'questions_author' => 'Your questions. Write them, send them for review, and a reviewer approves them.',
    'questions_all' => 'All questions. Only approved questions can be used in exams.',
    'question_new' => 'Write the question the way :people will see it.',
    'import' => 'Prepare the questions in Excel and upload the file as it is (.xlsx), or as CSV. Imported questions are saved as drafts for you to check before sending them for review.',
    'topics' => 'Questions are filed under topics. A shared topic, such as General Knowledge, can be used by every category. A category topic, such as Public Service Rules, belongs to one category.',

    // Exam day
    'check_in' => 'Sittings happening today and in the coming week. Open one to check :people in, admit them and unlock accounts.',
    'live_status' => 'Everyone admitted, by what they are doing.',
    'live_progress' => 'Those still writing, by the share of questions answered.',
    'live_time' => 'Those still writing, by the time they have left.',

    // Interns and intake
    'applicants' => 'Check each applicant\'s documents, then approve, reject with a reason, or return for correction.',
    'intakes' => 'Applicants can only register and edit their applications while a window is open. The year must match the cycle year of the recruitment exams.',
    'intake_edit' => 'Moving the closing date later lets applicants keep editing, including those you returned for correction.',

    // Practice exam and practice tests
    'practice' => 'The short exam anyone can try before exam day, on the real exam screen. Nothing is marked or saved.',
    'practice_question' => 'Anyone can see this question, so never use one from a real exam.',
    'prep_tests' => 'Tests staff take as often as they like to prepare for promotion exams, drawn from the practice bank. They reach them with the access codes you sell.',
    'prep_test_draw' => 'Choose the :topics and how many questions to draw from each. Students get a fresh draw every time they start.',
    'prep_codes' => 'Make access codes in batches and sell them. A student types a code in once; their access lasts the batch\'s number of days from that day.',
    'prep_packages' => 'Access students can buy online with Paystack. They get it as soon as they pay.',
    'prep_package_form' => 'Students see the name, price and what it opens, and pay on Paystack\'s page.',
    'prep_students' => 'Students join at the address below with one of your access codes.',

    // Results
    'results' => 'Choose an exam to see its ranked results, export them or, for exam officers, release them to :people.',
    'appeals' => ':People asking for a result to be checked. A check never edits what :people answered.',
    'key_correction' => ':exam. The question in the bank is not changed. Only this exam is marked again.',
    'results_status' => 'Everyone registered for this exam, by where they are.',
    'results_scores' => 'Marked :people in bands of ten, passed and failed.',
    'results_sections' => 'The average score in each section.',
    'results_sittings' => 'A large gap between sittings can mean one paper was harder. Check before finalising.',
    'analysis' => 'How each question performed, hardest first. Very low scores can mean a wrong answer key or a badly worded question. Very high scores may mean it is too easy to tell :people apart.',
    'analysis_difficulty' => 'Questions by the share of :people who got them right.',
    'analysis_answers' => 'Right, wrong or left blank, as a share of the answers.',

    // Dashboard charts
    'dash_progress' => 'How many got through each step, :period.',
    'dash_status' => 'Where each booked :person is now.',
    'dash_by_exam' => 'The busiest exams, :period.',
    'dash_scores' => ':People in each band of marks, :period.',
    'dash_outcomes' => 'Each month for the last year, by result.',
    'dash_recent' => 'The exams marked most recently.',
    'dash_upcoming' => 'Booked into sittings on each of the next seven days.',
    'dash_review' => 'Questions at each stage of review.',

];
