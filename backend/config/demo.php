<?php

return [
    /*
     * One-tap demo sign-in. Off unless DEMO_LOGIN=true. Demo accounts get random
     * passwords, so this server-side switch is the only way into them.
     */
    'login' => (bool) env('DEMO_LOGIN', false),

    /** Roles that have a one-tap demo account. "officer" is the district officer (DD); uao and saao are the upazila and union officers. */
    'roles' => ['farmer', 'agent', 'officer', 'uao', 'saao', 'buyer', 'admin'],
];
