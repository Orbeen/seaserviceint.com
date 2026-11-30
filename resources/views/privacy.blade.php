@extends('layouts.app')

@section('title', 'Privacy')

@section('content')
<div class="mx-auto mt-10 max-w-2xl space-y-3 rounded-lg border border-slate-200 bg-white p-6 shadow-sm">
    <h1 class="text-lg font-semibold">Privacy policy: Seaserv Mailer</h1>
    <p>Seaserv Mailer is an internal tool of Seaserv International. Only our own staff sign in to it. It sends our
        business emails from our own mailboxes (seaservint@gmail.com, office@seaservint.com, agency@seaservint.com) to
        contacts we add, and shows us their replies.</p>
    <p><strong>Gmail access.</strong> With the owner's permission, the tool uses the Gmail API to send email from
        seaservint@gmail.com, to read incoming mail in that mailbox to find replies, bounces and automatic
        answers to emails it sent, and to show the inbox to our signed-in staff on request. It stores the replies it
        matches; other mail is only displayed when opened and is not kept. Gmail data is not sold,
        not shared with anyone, not used for advertising and not used to train AI models. The sign-in token is stored
        encrypted on our server. The owner can remove access at any time in their Google Account
        (Security, Third-party connections).</p>
    <p><strong>People we email.</strong> We keep the address, name and company we entered and the emails exchanged.
        Every email has a link to stop further emails; after that we send nothing more.</p>
    <p>Questions or deletion requests: seaservint@gmail.com.</p>
</div>
@endsection
