<x-mail::layout>
<x-slot:header>
<x-mail::header :url="$dashboardUrl">
nought.one
</x-mail::header>
</x-slot:header>

# {{ $heading }}

@if ($appliedAt)
Your nought.one account transition was completed on **{{ $appliedAt }}**.
@else
Your nought.one account transition window is scheduled to end on **{{ $expiresAt }}**. This reminder does not mean that account restrictions have taken effect.
@endif

- Transition window opens: {{ $startsAt }}
- Scheduled transition deadline: {{ $expiresAt }}

<x-mail::button :url="$dashboardUrl">
Open your nought.one dashboard
</x-mail::button>

The nought.one team
</x-mail::layout>
