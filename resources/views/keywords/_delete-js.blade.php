<script>
    // Deletes search rows; a keyword whose last row goes is deleted too. A running search is kept.
    function deleteRuns(ids, keyword) {
        if (ids.length === 0) return;
        const what = keyword ? `"${keyword}"` : `${ids.length} selected row(s)`;
        if (!confirm(`Delete ${what}? A keyword whose only row this is goes too. This cannot be undone.`)) return;
        fetch(@json(route('keywords.destroy')), {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrfToken() },
            body: JSON.stringify({ ids }),
        }).then(r => r.json().then(data => { if (!r.ok) throw new Error(); kwToast(data.message); setTimeout(() => location.reload(), 600); }))
          .catch(() => alert('Could not delete. Please try again.'));
    }
</script>
