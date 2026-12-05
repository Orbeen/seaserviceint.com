@extends('layouts.app')

@section('title', 'Privacy')

@section('content')
<div class="mx-auto mt-10 max-w-2xl space-y-3 rounded-lg border border-slate-200 bg-white p-6 shadow-sm">
    <h1 class="text-lg font-semibold">Privacy policy: SeaServe Mailer</h1>
    <p>SeaServe Mailer is an internal tool of SeaServe International. Only our own staff sign in to it. It sends our
        business emails from our own mailbox (operations@seaserviceint.com) to contacts we add, and shows us their
        replies. It reads that mailbox to find replies, bounces and automatic answers, and shows the inbox to our
        signed-in staff on request. It stores the replies it matches; other mail is only displayed when opened and
        is not kept.</p>
    <p><strong>People we email.</strong> We keep the address, name and company we entered and the emails exchanged.
        Every email has a link to stop further emails; after that we send nothing more.</p>
    <p>Questions or deletion requests: operations@seaserviceint.com.</p>
</div>
@endsection
