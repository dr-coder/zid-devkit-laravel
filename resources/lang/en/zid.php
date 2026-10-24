<?php

return [
    'app_name' => 'My App',
    'welcome' => 'Welcome, :store',
    'connected' => 'Your store is connected.',
    'plan' => 'Current plan: :plan',
    'subscription' => [
        'warning' => 'Your subscription ends soon. Renew it from the Zid App Market to avoid interruption.',
        'suspended' => 'Your subscription is suspended. Some features are unavailable until you renew.',
        'expired' => 'Your subscription has expired.',
    ],
    'support' => [
        'title' => 'Help & support',
        'link' => 'Contact our support team',
        'missing' => 'Set ZID_SUPPORT_URL — an in-app support channel is required to publish on the Zid App Market.',
    ],
    'permissions_pending' => 'We added new permissions. Please reactivate the app from your Zid dashboard to approve them.',
    'install_failed' => [
        'title' => 'Installation could not be completed',
        'body' => 'Something went wrong while connecting your store. Try activating the app again from the App Market, and contact support if it keeps happening.',
    ],
    'errors' => [
        'state_mismatch' => 'Invalid session. Please try again from the App Market.',
        'missing_code' => 'Authorization code is missing.',
        'no_store' => 'Could not identify the store.',
        'unknown_store' => 'Store not found or the app is not installed.',
    ],
];
