<?php

return [
    /*
     * One-tap demo sign-in. Off unless DEMO_LOGIN=true. Demo accounts get random
     * passwords, so this server-side switch is the only way into them.
     */
    'login' => (bool) env('DEMO_LOGIN', false),

    /** Roles that have a one-tap demo account. */
    'roles' => ['farmer', 'agent', 'officer', 'buyer', 'admin'],
];
