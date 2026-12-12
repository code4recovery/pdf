const OUTCOME_MEANINGS = {
    fetch_failed: "The feed couldn't be downloaded",
    blocked: "The site's bot protection blocked us",
    parse_failed: "The feed downloaded but couldn't be read",
    cover_rejected: 'An uploaded cover was refused',
    error: 'Unexpected crash — check Sentry',
};

const FEED_STATUS_MEANINGS = {
    401: 'TSML data sharing is turned off',
    403: 'The feed site refused the request',
    404: "The feed address doesn't exist",
    500: 'The feed site had a server error',
};

/** 'fetch_failed' → 'Fetch failed'. */
export function outcomeLabel(outcome) {
    const words = outcome.replaceAll('_', ' ');

    return words.charAt(0).toUpperCase() + words.slice(1);
}

export function failureMeaning(row) {
    // A block can arrive with any status, including 200, so the status alone would mislead.
    if (row.outcome === 'blocked') {
        return OUTCOME_MEANINGS.blocked;
    }

    return FEED_STATUS_MEANINGS[row.upstream_status] ?? OUTCOME_MEANINGS[row.outcome] ?? '';
}
