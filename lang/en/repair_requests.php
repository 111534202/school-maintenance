<?php

// i18n: Repair request module (board, create form, detail page: dispatch/start/
// accept/reject/reassign). Keep the keys identical to lang/zh_TW/repair_requests.php.
return [
    'board_title' => 'Repair Request Board',
    'add_request' => 'New Repair Request',
    'empty_list' => 'No repair requests match the current filter.',

    // 報修看板篩選列的文字。
    'filter' => [
        'status' => 'Status',
        'status_all' => 'All',
        'location' => 'Classroom / Location',
        'location_placeholder' => 'e.g. A101',
        'assignee' => 'Technician',
        'assignee_placeholder' => 'e.g. John Smith',
        'classroom' => 'Classroom',
        'classroom_all' => 'All classrooms',
        // Notice shown when arriving from the device list (?device_id=); :device is replaced with the device code.
        'only_device' => 'Showing repair requests of device ":device" only',
        // Notice shown when arriving from the dashboard's "Overdue Repairs" card (?overdue=1).
        'only_overdue' => 'Showing overdue repair requests only (open and past the scheduled time)',
    ],

    // 報修看板表格欄位標題。
    'table' => [
        'title' => 'Title',
        'device_location' => 'Device / Location found',
        'impact_level' => 'Impact Level',
        'is_class_affected' => 'Affects Class',
        'status' => 'Status',
        'assignee' => 'Technician',
        'submitted_at' => 'Submitted At',
        'waiting_time' => 'Waiting Time',
    ],

    'unassigned' => 'Unassigned',
    // Overdue badge (shown next to the status when the case is still open and past its scheduled time).
    'overdue' => 'Overdue',
    'active_case_suffix' => '(:count open case(s))',
    'not_filled' => 'Not filled in',
    'yes' => 'Yes',
    'no' => 'No',

    // 影響程度（輕微／中等／嚴重）的顯示名稱。
    'impact_level' => [
        'low' => 'Low',
        'medium' => 'Medium',
        'high' => 'High',
    ],

    // 報修單狀態的顯示名稱；鍵必須和 App\Enums\RepairRequestStatus 的值一致。
    'status' => [
        'pending' => 'New',
        'assigned' => 'Assigned',
        'in_progress' => 'In Progress',
        'pending_review' => 'Pending Review',
        'completed' => 'Completed',
        'aborted' => 'Aborted',
    ],

    // 新增頁的文字。
    'create' => [
        'title' => 'New Repair Request',
        'from_kb_notice' => 'Continuing from knowledge base article ":title" — the steps above did not solve it. Please fill in the details below to submit a repair request.',
        'section_device' => 'Device',
        'section_issue' => 'Issue Details',
        'section_attachments' => 'Attachments',
        'title_label' => 'Request Title',
        'device_code_label' => 'Device (search, scan or type the code)',
        'device_code_placeholder' => 'Search by device code, category or classroom, e.g. DEV-0001',
        'device_code_hint' => 'Use a barcode scanner, the camera, or type the device or asset code — the device info is filled in automatically.',
        'scan_button' => 'Scan with camera',
        'scan_title' => 'Scan device barcode / QR',
        'scan_hint' => 'Point the camera at the barcode or QR sticker on the device. The device info is filled in automatically once it is scanned.',
        'scan_insecure' => 'Browsers only allow camera access on HTTPS or localhost. Use an HTTPS address, or type the device code into the field.',
        'scan_camera_error' => 'Could not open the camera. Make sure the browser is allowed to use it, or type the device code into the field.',
        'scan_library_error' => 'Failed to load the scanner component (possibly a network issue). Type the device code into the field instead.',
        'device_lookup_error' => "Couldn't find that device code — check the barcode or describe the device in the text field below instead.",
        'device_display_label' => 'Scanned device: ',
        'device_note_label' => 'Device Location / Description (if no barcode)',
        'device_note_hint' => 'If you scanned a device, the real device record is used automatically — these two fields can stay empty.',
        'location_label' => 'Location found (optional)',
        'description_label' => 'Issue Description',
        'description_prefill' => "Already tried the steps from \":title\", still not resolved:\n",
        'impact_level_label' => 'Impact Level',
        'affects_class_label' => 'Currently affecting class',
        'attachments_label' => 'Photos/Videos of the issue (optional, up to 5 files, jpg/png/pdf/mp4/mov/webm, 5MB in total)',
        'submit' => 'Submit Repair Request',
    ],

    // 詳細頁的文字。
    'show' => [
        'back_to_board' => 'Back to Board',
        'device_location_prefix' => 'Device / Location: ',
        'impact_level_prefix' => 'Impact Level: ',
        'affects_class_prefix' => 'Affects Class: ',
        'status_prefix' => 'Status: ',
        'assignee_prefix' => 'Technician: ',
        'scheduled_suffix' => '(suggested for :datetime)',
        'submitted_prefix' => 'Submitted At: ',
        'last_rejection_reason_prefix' => 'Last Rejection Reason: ',
        'description_heading' => 'Issue Description',
        'attachments_heading' => 'Attachments',

        'dispatch_heading' => 'Dispatch',
        'assignee_field_label' => 'Technician',
        'assignee_field_placeholder' => 'Select a technician',
        'scheduled_field_label' => 'Suggested Time (optional)',
        'confirm_dispatch' => 'Confirm Dispatch',
        'start_processing' => 'Start Processing',
        'fill_repair_log' => 'Fill In Repair Log',

        'reassign_summary' => 'Reassign Technician',
        'reassign_to_label' => 'Reassign To (Technician)',
        'confirm_reassign' => 'Confirm Reassign',

        'acceptance_heading' => 'Acceptance',
        'accept_pass' => 'Accept & Close Case',
        'accept_fail_summary' => 'Reject & Send Back for Rework',
        'rejection_reason_label' => 'Rejection Reason (visible to the technician, please be specific)',
        'confirm_reject' => 'Confirm Reject',

        'repair_logs_heading' => 'Repair Logs',
        'processing_time_prefix' => 'Processing Time: ',
        'total_hours_suffix' => '(:hours hours total)',
        'cause_prefix' => 'Cause: ',
        'resolution_prefix' => 'Resolution: ',
        'parts_used_prefix' => 'Parts Used: ',
        'log_attachments_prefix' => 'Before/After Photos/Videos: ',
    ],

    // 操作成功後顯示的綠色訊息。
    'flash' => [
        'submitted' => 'Repair request submitted.',
        'dispatched' => 'Dispatched.',
        'reassigned' => 'Reassigned.',
        'mail_failed' => 'However, the notification email could not be sent (please check the mail settings); please tell the technician yourself.',
        'started' => 'Marked as in progress.',
        'completed' => 'Accepted and closed.',
        'rejected' => 'Sent back for rework.',
    ],

    // 操作被擋下時顯示的紅色錯誤訊息。
    'errors' => [
        'invalid_transition' => 'Cannot change the case from ":from" to ":to" — that is not an allowed status transition.',
        'reassign_invalid_status' => 'The case status is ":status", not "Assigned" or "In Progress" — it cannot be reassigned.',
        'cancelled' => 'This repair request has been cancelled.',
    ],
];
