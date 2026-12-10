<?php

// Customer-facing texts for account deletion (public page /account/delete and e-mails). Arabic: lang/ar/account_deletion.php.
return [
    'mail' => [
        'greeting' => 'Hello,',
        'footer' => 'You received this email because an account deletion request was made for this address on TKT House.',
        'reference' => 'Request reference: :reference',
        'contact' => 'Questions? Reply to this email or contact us:',
        'not_you' => 'If you did not ask to delete your account, contact us straight away.',
        'received' => [
            'subject' => 'We received your account deletion request',
            'title' => 'Deletion request received',
            'intro' => 'We received a request to delete your TKT House account. This is a request: your account has not been deleted yet.',
            'next' => 'Our team will review it and email you again when your account has been deleted, or if something has to happen first (for example, if you still have tickets for an event that has not taken place yet).',
            'timeframe' => 'We aim to complete requests within :days days.',
            'retained' => 'When your account is deleted, your personal details are removed. Records of orders, payments, refunds and invoices are kept without your contact details for as long as the law requires.',
        ],
        'completed' => [
            'subject' => 'Your TKT House account has been deleted',
            'title' => 'Your account has been deleted',
            'intro' => 'Your TKT House account has been deleted. You can no longer sign in with it on the website or in the app, and you will not receive app notifications from it.',
            'retained' => 'Your personal details have been removed. Records of your orders, payments, refunds and invoices are kept without your contact details, for as long as tax and accounting law requires.',
            'new_account' => 'You are welcome to create a new account at any time.',
        ],
        'on_hold' => [
            'subject' => 'Your account deletion request: action needed first',
            'title' => 'We can\'t complete your request yet',
            'intro' => 'We have reviewed your account deletion request, but we can\'t complete it yet, for this reason:',
            'follow_up' => 'We will look at it again on or after :date and email you when it is done.',
            'next' => 'You don\'t need to send a new request. If you want to cancel your request, or if anything in this email is wrong, contact us.',
        ],
        'rejected' => [
            'subject' => 'Your account deletion request was closed',
            'title' => 'Your request was closed',
            'intro' => 'Your account deletion request was closed without deleting the account, for this reason:',
            'appeal' => 'If you disagree, reply to this email and we will review it again. You can also send a new request at any time from tkthouse.com/account/delete or the app.',
        ],
    ],
];
