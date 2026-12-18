@php
    $variant = match ($status) {
        'confirmed' => 'success', 'checked_in' => 'info', 'checked_out' => 'default', 'held' => 'warning', 'conflict' => 'danger',
        'cancelled', 'no_show', 'expired', 'released' => 'danger', default => 'default',
    };
@endphp
<x-admin.badge :variant="$variant">{{ $label }}</x-admin.badge>
