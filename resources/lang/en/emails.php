<?php

return [

    'new_ticket' => [
        'heading' => 'New Support Ticket',
        'intro' => 'A new support ticket has been created.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'priority_label' => 'Priority',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    'assigned' => [
        'heading' => 'Ticket Assigned to You',
        'intro' => 'A support ticket has been assigned to you.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'priority_label' => 'Priority',
        'status_label' => 'Status',
        'button' => 'View Ticket',
        'closing' => 'Please review and respond at your earliest convenience.',
        'thanks' => 'Thank you',
    ],

    'reply' => [
        'heading' => 'New Reply on :reference',
        'intro' => 'A new reply has been added to your support ticket.',
        'subject_label' => 'Subject',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    'resolved' => [
        'heading' => 'Ticket Resolved',
        'intro' => 'Your support ticket has been resolved.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'reopen_note' => 'If you need further assistance, you can reopen this ticket.',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    'status_changed' => [
        'heading' => 'Ticket Status Updated',
        'intro' => 'The status of your support ticket has been updated.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'previous_status_label' => 'Previous Status',
        'new_status_label' => 'New Status',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    'escalated' => [
        'heading' => 'Ticket Escalated',
        'intro' => 'A support ticket has been escalated.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'priority_label' => 'Priority',
        'reason_label' => 'Reason',
        'attention_note' => 'Immediate attention is required.',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    'sla_breach' => [
        'heading' => 'SLA Breach Alert',
        'intro' => 'An SLA has been breached on a support ticket.',
        'reference_label' => 'Reference',
        'subject_label' => 'Subject',
        'priority_label' => 'Priority',
        'breach_type_label' => 'Breach Type',
        'first_response' => 'First Response',
        'resolution' => 'Resolution',
        'attention_note' => 'Immediate attention is required.',
        'button' => 'View Ticket',
        'thanks' => 'Thank you',
    ],

    // Agent reply by email. The marker is written as "##- <text> -##";
    // the inbound side cuts any line between "##-" and "-##".
    'reply_marker' => 'Reply above this line',
    'agent_reply_hint' => 'Reply to this email to answer the customer, or start with #note for an internal note.',

    'agent_reply_rejected' => [
        'subject' => 'Your reply to :reference did not post',
        'intro' => 'Your emailed reply to ticket :reference did not post: :reason',
        'next_step' => 'Open the ticket to reply there instead.',
        'button' => 'View Ticket',
        'reasons' => [
            'sender_mismatch' => 'it was sent from an address that does not match your account.',
            'not_authenticated' => 'your mail server did not prove the message came from your domain (DMARC, or SPF and DKIM, did not pass).',
            'authentication_not_configured' => 'sender checks for replies by email are not set up yet. An administrator needs to finish the setup under Settings > Replies by Email.',
            'domain_not_allowed' => 'replies by email are not accepted from your email domain.',
            'no_access' => 'you no longer have access to this ticket.',
            'ticket_not_found' => 'the ticket no longer exists.',
            'empty_body' => 'no new text was found above the quoted message.',
        ],
    ],

];
