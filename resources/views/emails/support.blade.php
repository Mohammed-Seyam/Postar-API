@extends('emails.layouts.base', ['dir' => 'ltr'])

@section('title', 'New Support Request')

@section('content')
    <x-email.heading eyebrow="{{ $isPriority ? 'Priority support' : 'Support' }}">New support request</x-email.heading>

    @if ($isPriority)
        <p style="margin:0 0 18px; padding:10px 14px; background-color:#fff4e5; border-radius:10px; font-weight:600; color:#8a4b00;">Priority: {{ ucfirst($planName) }} plan customer — answer first.</p>
    @endif

    <p style="margin:0 0 4px; font-size:14px; color:#5b5b63;">From</p>
    <p style="margin:0 0 18px; font-weight:600; color:#0b0b0f;">{{ $user->name }} &lt;{{ $user->email }}&gt; · {{ ucfirst($planName) }} plan</p>

    <p style="margin:0 0 6px; font-size:14px; color:#5b5b63;">Message</p>
    <div dir="auto" style="padding:14px 16px; background-color:#f4f4f6; border-radius:12px; white-space:pre-wrap; color:#27272a;">{{ $messageContent }}</div>
@endsection
