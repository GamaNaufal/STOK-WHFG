const outcomes = {
    ok: {label: 'OK', sound: 'success'},
    ng: {label: 'NG', sound: 'error'},
    duplicate: {label: 'Duplikat', sound: 'duplicate'},
};

export function opnameFeedback(data, paste) {
    if (paste && !paste.done) return null;

    let outcome = data.outcome;
    if (paste) outcome = paste.ng > 0 ? 'ng' : paste.duplicates > 0 ? 'duplicate' : 'ok';
    const message = paste
        ? `${paste.total} ID diperiksa, ${paste.ng} NG, ${paste.duplicates} duplikat.`
        : data.box_number+' · '+data.message;
    return {outcome, ...outcomes[outcome], message};
}
