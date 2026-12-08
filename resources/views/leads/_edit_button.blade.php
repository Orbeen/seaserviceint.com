{{-- Opens the Edit popup on Leads filled with this contact ($lead). --}}
<button type="button" data-edit="{{ json_encode(['url' => route('leads.contact', $lead), 'who' => $lead->email ?? $lead->phone] + $lead->only('name', 'company', 'company_imo', 'country', 'phone', 'whatsapp', 'address', 'website')) }}"
        class="mb-1 rounded border border-slate-300 px-2 py-0.5 text-xs hover:bg-slate-100">Edit</button>
