<?php

declare(strict_types=1);

/*
 * System settings: the rules the whole system follows that an administrator may need to change.
 * Each has a standard value and a range it must stay inside, so a typing slip cannot switch off a
 * safety limit. Anything not listed here (the 6-digit PIN length, for example) is deliberately fixed.
 */
return [
    'groups' => [
        'features' => ['title' => 'Features', 'text' => 'Parts of the system your organisation can switch on or off.'],
        'exam_day' => ['title' => 'Exam day', 'text' => 'Check-in, PINs and the exam clock.'],
        'results' => ['title' => 'Candidates checking their results', 'text' => 'How long they can read, and how hard it is to guess a PIN.'],
        'interns' => ['title' => 'Intern applications', 'text' => 'Email verification and passwords for applicants.'],
        'staff' => ['title' => 'Staff accounts', 'text' => 'Rules for the people who run the system.'],
        'appeals' => ['title' => 'Asking for a remark', 'text' => 'When candidates may ask for their result to be checked.'],
    ],

    'items' => [
        // ---- Features
        'features.applicant_portal' => [
            'group' => 'features', 'label' => 'Applicants register online for exams', 'unit' => '(0 = off, 1 = on)', 'default' => 1, 'min' => 0, 'max' => 1,
            'help' => 'Applicants sign up, upload their documents and get an application number, and exam officers approve them. Off: candidates come only from imported lists.',
        ],
        'features.list_approval' => [
            'group' => 'features', 'label' => 'A second exam officer approves each imported candidate list', 'unit' => '(0 = off, 1 = on)', 'default' => 1, 'min' => 0, 'max' => 1,
            'help' => 'Off: a list is approved and locked as soon as it is imported.',
        ],
        'features.network_restriction' => [
            'group' => 'features', 'label' => 'Exams can be kept to the exam centre\'s network', 'unit' => '(0 = off, 1 = on)', 'default' => 0, 'min' => 0, 'max' => 1,
            'help' => 'On: exam officers can list the centre\'s network addresses for an exam or a sitting, and candidates can only sign in and answer from there. Off: candidates can sit from anywhere their PIN works.',
        ],
        'features.committee' => [
            'group' => 'features', 'label' => 'Committee role', 'unit' => '(0 = off, 1 = on)', 'default' => 1, 'min' => 0, 'max' => 1,
            'help' => 'Committee members can read results, remarks and the audit log, and change nothing. Off: committee accounts cannot open any of these.',
        ],

        // ---- Exam day
        'checkin.opens_hours_before' => [
            'group' => 'exam_day', 'label' => 'Check-in opens before a sitting starts', 'unit' => 'hours', 'default' => 2, 'min' => 0, 'max' => 24,
            'help' => 'Invigilators cannot check candidates in earlier than this.',
        ],
        'exam.pin_grace_minutes' => [
            'group' => 'exam_day', 'label' => 'A PIN still works after the sitting ends for', 'unit' => 'minutes', 'default' => 60, 'min' => 0, 'max' => 720,
            'help' => 'Only matters for finishing an exam that is already under way.',
        ],
        'exam.max_wrong_pins' => [
            'group' => 'exam_day', 'label' => 'Wrong PINs before an account locks', 'unit' => 'tries', 'default' => 5, 'min' => 3, 'max' => 10,
            'help' => 'An invigilator unlocks it. Lower is safer.',
        ],
        'exam.max_time_grants' => [
            'group' => 'exam_day', 'label' => 'Times an invigilator can give one candidate time back', 'unit' => 'times', 'default' => 2, 'min' => 1, 'max' => 5,
            'help' => 'Per candidate, per exam. Exam officers are not limited, but every grant needs a reason and is logged.',
        ],
        'exam.timer_grace_seconds' => [
            'group' => 'exam_day', 'label' => 'Extra time the server allows for a slow connection', 'unit' => 'seconds', 'default' => 2, 'min' => 0, 'max' => 10,
            'help' => 'An answer arriving this late after the question closed is still accepted.',
        ],
        'practice.seconds_per_question' => [
            'group' => 'exam_day', 'label' => 'Time for each question in the practice exam', 'unit' => 'seconds', 'default' => 40, 'min' => 10, 'max' => 300,
            'help' => 'The practice exam anyone can try before exam day. Its questions are set under Exams > Practice exam.',
        ],
        'exam.warn_seconds' => [
            'group' => 'exam_day', 'label' => 'The clock turns amber when this many seconds are left', 'unit' => 'seconds', 'default' => 10, 'min' => 5, 'max' => 60,
            'help' => 'A quiet visual warning. There is no sound.',
        ],
        'exam.critical_seconds' => [
            'group' => 'exam_day', 'label' => 'The clock turns red when this many seconds are left', 'unit' => 'seconds', 'default' => 5, 'min' => 2, 'max' => 30,
            'help' => 'Must be lower than the amber warning.',
        ],
        'exam.tab_grace_seconds' => [
            'group' => 'exam_day', 'label' => 'Leaving the exam tab counts only after', 'unit' => 'seconds', 'default' => 1, 'min' => 1, 'max' => 10,
            'help' => 'Shorter glances are ignored. Leaving the tab is always flagged for review. It costs marks only if the tab-away penalty below is switched on.',
        ],
        'exam.tab_penalty_enabled' => [
            'group' => 'exam_day', 'label' => 'Take marks off for staying away from the exam tab', 'unit' => '(0 = off, 1 = on)', 'default' => 0, 'min' => 0, 'max' => 1,
            'help' => 'Applies to exams submitted while it is on. The rules below are fixed for each candidate when they submit, and exam officers can waive a penalty with a reason. Switching it off stops all penalties at the next recalculation.',
        ],
        'exam.tab_allowed_seconds' => [
            'group' => 'exam_day', 'label' => 'Longest time away from the tab that is free', 'unit' => 'seconds', 'default' => 10, 'min' => 5, 'max' => 120,
            'help' => 'Each absence longer than this counts once, however long it lasts.',
        ],
        'exam.tab_free_absences' => [
            'group' => 'exam_day', 'label' => 'Long absences forgiven before marks are taken', 'unit' => 'absences', 'default' => 2, 'min' => 0, 'max' => 10,
            'help' => 'For accidents, such as a pop-up or a dropped connection.',
        ],
        'exam.tab_penalty_marks' => [
            'group' => 'exam_day', 'label' => 'Marks taken for each long absence after that', 'unit' => 'marks', 'default' => 1, 'min' => 0, 'max' => 5,
            'help' => 'Taken from the total, never from a section. The score from the answers is kept and shown alongside.',
        ],
        'exam.tab_penalty_cap' => [
            'group' => 'exam_day', 'label' => 'Most marks one candidate can lose this way', 'unit' => 'marks', 'default' => 5, 'min' => 0, 'max' => 50,
            'help' => 'A total can never go below zero.',
        ],

        // ---- Results
        'results.read_minutes' => [
            'group' => 'results', 'label' => 'A candidate can read their results for', 'unit' => 'minutes', 'default' => 30, 'min' => 5, 'max' => 120,
            'help' => 'After this they must enter their number and PIN again.',
        ],
        'results.pin_tries' => [
            'group' => 'results', 'label' => 'Wrong PINs before results lock for a number', 'unit' => 'tries', 'default' => 5, 'min' => 3, 'max' => 10,
            'help' => 'Lower is safer. The PIN is only 6 digits.',
        ],
        'results.pin_lock_minutes' => [
            'group' => 'results', 'label' => 'How long that lock lasts', 'unit' => 'minutes', 'default' => 15, 'min' => 5, 'max' => 120,
            'help' => 'Longer is safer against guessing.',
        ],
        'results.pin_tries_per_day' => [
            'group' => 'results', 'label' => 'Most wrong PINs for one number in a day', 'unit' => 'tries', 'default' => 20, 'min' => 5, 'max' => 50,
            'help' => 'Past this the exam office has to help.',
        ],
        'results.code_minutes' => [
            'group' => 'results', 'label' => 'An emailed code lasts', 'unit' => 'minutes', 'default' => 15, 'min' => 5, 'max' => 60,
            'help' => 'For staff who lost their PIN.',
        ],
        'mail.enabled' => [
            'group' => 'results', 'label' => 'Send emails from the system', 'unit' => '(0 = off, 1 = on)', 'default' => 0, 'min' => 0, 'max' => 1,
            'help' => 'Turn on only once a sending domain is set up. While off, emailed codes and email notifications are unavailable.',
        ],
        'mail.notice_daily_limit' => [
            'group' => 'results', 'label' => 'Bulk emails per day', 'unit' => 'emails (0 = no limit)', 'default' => 80, 'min' => 0, 'max' => 100000,
            'help' => '"Results are out" and "result corrected" emails stop for the day once this many emails have gone out (the day starts at midnight UTC). The rest go out when you send again the next day. Codes are never held back. Keep it below your email plan\'s daily allowance (100 on Resend\'s free plan) so codes still get through; 0 on a plan with no daily allowance.',
        ],

        // ---- Interns
        'intern.document_storage_limit_mb' => [
            'group' => 'interns', 'label' => 'Document storage limit', 'unit' => 'MB', 'default' => 9000, 'min' => 100, 'max' => 1000000,
            'help' => 'New passport photos and documents are refused once all applicants\' files together reach this size. Cloudflare R2\'s free plan holds 10 GB (10240 MB) and has no spending cap, so keep this below it to stay free.',
        ],
        'intern.otp_minutes' => [
            'group' => 'interns', 'label' => 'An emailed verification code lasts', 'unit' => 'minutes', 'default' => 15, 'min' => 5, 'max' => 60,
            'help' => '',
        ],
        'intern.otp_max_attempts' => [
            'group' => 'interns', 'label' => 'Wrong verification codes before it locks', 'unit' => 'tries', 'default' => 5, 'min' => 3, 'max' => 10,
            'help' => 'The applicant then asks for a new code.',
        ],
        'intern.otp_resend_seconds' => [
            'group' => 'interns', 'label' => 'Wait before another code can be sent', 'unit' => 'seconds', 'default' => 60, 'min' => 30, 'max' => 300,
            'help' => '',
        ],
        'intern.min_documents' => [
            'group' => 'interns', 'label' => 'Documents an applicant must upload before submitting', 'unit' => 'documents', 'default' => 2, 'min' => 1, 'max' => 5,
            'help' => 'Credentials and supporting documents, not counting the passport photo. An applicant can upload up to 8.',
        ],
        'intern.min_password_length' => [
            'group' => 'interns', 'label' => 'Shortest applicant password', 'unit' => 'characters', 'default' => 8, 'min' => 6, 'max' => 32,
            'help' => 'Applies to new accounts. They also need letters and numbers.',
        ],

        // ---- Staff
        'staff.min_password_length' => [
            'group' => 'staff', 'label' => 'Shortest staff password', 'unit' => 'characters', 'default' => 10, 'min' => 6, 'max' => 32,
            'help' => 'Applies when a password is next changed. Staff also need upper and lower case letters and numbers.',
        ],

        // ---- Appeals
        'appeals.window_days' => [
            'group' => 'appeals', 'label' => 'Candidates can ask for a remark for', 'unit' => 'days', 'default' => 7, 'min' => 0, 'max' => 60,
            'help' => 'Counted from the day results are released. 0 switches online requests off; the exam office can still log one for a candidate.',
        ],
        'appeals.max_per_exam' => [
            'group' => 'appeals', 'label' => 'Requests one candidate may make per exam', 'unit' => 'requests', 'default' => 1, 'min' => 1, 'max' => 3,
            'help' => 'The exam office can log one more for a candidate if there is a good reason.',
        ],
    ],
];
