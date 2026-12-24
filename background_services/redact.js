'use strict';

/*
 * Make a beanstalk job (or its parsed data) safe to write to a log.
 *
 * Jobs queued by ODR carry the API login (api_user / api_key from parameters.yml) and other
 * secrets. The workers log their jobs, and those logs live in app/logs, so every value whose key
 * looks like a credential is replaced with "[redacted]" before it is printed.
 *
 *   console.log('Job Data: ', redact(job));     // { id, data: '{"api_key":"[redacted]",...}' }
 *   console.log('The Data: ', redact(data));    // a parsed copy, credentials replaced
 *
 * The original object is never changed.
 */

const SECRET_KEY = /^(api_user|api_key|password|username|token|bearer|secret|beanstalk_api_key|bridge_token)$/i;

function scrub(value, depth) {
    if (depth > 20 || value === null || typeof value !== 'object') return value;
    if (Array.isArray(value)) return value.map(v => scrub(v, depth + 1));
    const out = {};
    for (const key of Object.keys(value)) {
        out[key] = SECRET_KEY.test(key) ? '[redacted]' : scrub(value[key], depth + 1);
    }
    return out;
}

function scrubString(str) {
    try {
        return JSON.stringify(scrub(JSON.parse(str), 0));
    }
    catch (e) {
        // Not JSON: blank out anything that looks like "key":"value" for a secret key
        return String(str).replace(
            /("(?:api_user|api_key|password|username|token|bearer|secret|beanstalk_api_key|bridge_token)"\s*:\s*)"(?:[^"\\]|\\.)*"/gi,
            '$1"[redacted]"'
        );
    }
}

function redact(job) {
    if (job === null || job === undefined) return job;
    if (typeof job === 'string') return scrubString(job);
    if (typeof job !== 'object') return job;
    const copy = scrub(job, 0);
    // A reserved beanstalk job keeps its payload as a JSON string in .data
    if (typeof job.data === 'string') copy.data = scrubString(job.data);
    return copy;
}

module.exports = redact;
