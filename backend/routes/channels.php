<?php

use Illuminate\Support\Facades\Broadcast;

// Tenant isolation for real-time updates: a user can only subscribe to their own channel.
Broadcast::channel('users.{id}', fn ($user, $id) => (int) $user->id === (int) $id);
