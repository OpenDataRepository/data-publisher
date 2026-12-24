require('./dev_env');  // load .env + relax Node TLS for self-signed dev hosts
/*
 * https://github.com/akeyboardlife/puppeteer-save-svg/blob/master/main.js
 */

const api = require('./api_client');
const fs = require('fs');

const bs = require('nodestalker');
const client = bs.Client('127.0.0.1:11300');
const tube = 'odr_paragenetic_modes_record_builder';
const Memcached = require("memcached-promise");

let memcached_client;
let token = '';

function delay(time) {
    return new Promise(function(resolve) {
        setTimeout(resolve, time)
    });
}

async function getToken(record) {
    // Get new token and set timestamp
    // console.log('API URL: ', record.api_login_url);
    let post_data = {
        'username': record.api_user,
        'password': record.api_key
    };
    let token_obj = await apiCall(record.api_login_url, post_data, 'POST');
    token_obj.timestamp = Date.now();
    await memcached_client.set('ima_api_token', JSON.stringify(token_obj), 180);
    return token_obj;
}

async function app() {
    memcached_client = new Memcached('localhost:11211', {retries: 10, retry: 10000, remove: false});

    console.log('IMA Paragenetic Modes Builder Start');
    client.watch(tube).onSuccess(function(data) {
        function resJob() {
            client.reserve().onSuccess(async function(job) {
                // console.log('Reserved (' + Date.now() + '): ' , job);

                // Declared out here so the catch block can re-queue it with its progress state
                let record;
                try {
                    record = JSON.parse(job.data);

                    console.log('Starting job: ' + job.id);




                    // Login/get token
                    // Get token from memcached
                    token = '';

                    let token_data = await memcached_client.get('ima_api_token');
                    if (token_data !== undefined && token_data !== '') {
                        let token_object = JSON.parse(token_data);
                        /*
                          {
                            token: [token],
                            timestamp: [timestamp] // seconds since epoch UTC
                          }
                        */
                        // if token timestamp > 2 minutes old, get new token
                        if (token_object.timestamp < (Date.now() - 2 * 60 * 1000)) {
                            // Get new token and set timestamp
                            let token_obj = await getToken(record);
                            token = token_obj.token;
                        } else {
                            token = token_object.token;
                        }
                    } else {
                        // Set token
                        let token_obj = await getToken(record);
                        token = token_obj.token;
                    }

                    if(record._output_done) {
                        // An earlier attempt wrote this record's output, then lost its connection before
                        //  reporting progress.  Writing the output again would duplicate it.
                        await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'IMA_PM_', record, token);
                        client.deleteJob(job.id).onSuccess(function(del_msg) {
                            resJob();
                        });
                        return;
                    }







                    // Check Status of Job
                    // console.log(data.api_job_status_url + ' -- ' + data.tracked_job_id);
                    /*
                    let status_url = record.api_job_status_url + '/' + record.tracked_job_id + '/0';
                    let tracked_job = await apiCall(status_url, '', 'GET');
                    if(
                        tracked_job.error !== undefined
                        && ( tracked_job.error.code === 500
                            || tracked_job.error.code === 404)
                    ) {
                        throw Error('Job canceled.');
                    }

                     */

                    let record_url = record.base_url + '/api/v5/dataset/record/' + record.unique_id;

                    // Need to get token??
                    let record_data = await loadPage(record_url);
                    // A non-public record goes in no public list, even when the builder's account can
                    //  see it: count it as done and move on
                    if(!api.isPublicRecord(record_data)) {
                        console.log('Non-public record ' + record.unique_id + ': skipped');
                        await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'IMA_PM_', record, token);
                        client.deleteJob(job.id).onSuccess(function(del_msg) {
                            resJob();
                        });
                        return;
                    }
                    // console.log(record_data);

                    let content = '' +
                        'paragenetic_modes[\'' + record_data['records_' + record_data.database_uuid][0]['record_uuid'] + '\']={ "tags": "' +
                            await findValue(record.paragenetic_modes_record_map.tags_field_uuid, record_data) +
                        '"};\n';

                    // console.log('CONTENT: ' + content);
                    // console.log('writeFile: ' + record.base_path + record.pm_data + '.' + record.file_extension);
                    await appendFile( record.base_path + record.pm_data + '.' + record.file_extension, content);


                    /*
                        {
                           "user_email": "nate@opendatarepository.org",
                           "job": {
                               "tracked_job_id": 1866,
                               "random_key": "random_key_1866",
                               "job_order": 0,
                               "line_count": 1
                           }
                       }
                    */
                    // Output written: from here on a retry only reports progress
                    record._output_done = true;
                    let worker_job = await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'IMA_PM_', record, token);
                    // console.log('Worker Job: ', worker_job);

                    client.deleteJob(job.id).onSuccess(function(del_msg) {
                        // console.log('Deleted Success (' + Date.now() + ')');
                        resJob();
                    });
                }
                catch (e) {
                    // TODO need to put job as unfinished - maybe not due to errors
                    console.log('Error occurred: ', e);
                    // A dropped connection: put the job back rather than lose this record.
                    //  Anything else is a problem with the record: log it and count it as done,
                    //  so the run still finishes.
                    if(!await api.requeueIfConnectionError(e, client, tube, job, record)) {
                        await api.skipInvalidRecord(e, job, record, 'IMA_PM_', token, tube);
                    }
                    client.deleteJob(job.id).onSuccess(function() {
                        // console.log('Deleted (' + Date.now() + '): ' , job);
                        console.log('Deleted due to Error (' + Date.now() + '): ' , job.id);
                        resJob();
                    });
                }
            });
        }
        resJob();
    });
}

async function writeFile(file_name, content) {
    try {
        fs.writeFileSync(file_name, content);
        // file written successfully
    } catch (err) {
        console.log(err);
    }
}

async function appendFile(file_name, content) {
    try {
        fs.appendFileSync(file_name, content);
        // file written successfully
    } catch (err) {
        console.log(err);
    }
}

function formatChemistry(str) {

    // No point running regexp if there's nothing in the string
    if (str === ' ')
        return str;

    // Apply the superscripts...
    str = str.replace(/_([^_]+)_/g, '<sub>$1</sub>');

    // Apply the superscripts...
    str = str.replace(/\^([^\^]+)\^/g, '<sup>$1</sup>');

    // Redo the boxes...
    while ( str.indexOf('[box]') !== -1 )
        str = str.replace(/\[box\]/, '&#9744;'); // <span style="border: 1px solid #333; font-size:7px;">&nbsp;&nbsp;&nbsp;</span>');

    return str;
    // str = str.replace(/'/g, "\\'");

}

async function loadPage(page_url) {
    return await apiCall(page_url, '', 'GET');
}

async function findValue(field_uuid, record) {
    /*
    if(
        record !== undefined
        && record['fields_' + record.template_uuid] !== undefined
        && record['fields_' + record.template_uuid].length > 0
    ) {
        let fields = record['fields_' + record.template_uuid];
        // Using V5 we can directly access the field

        for(let i = 0; i < fields.length; i++) {
            // console.log('Field: ', fields[i][Object.keys(fields[i])[0]]);
            // Fix to match v5 record format from API template system
            let the_field = fields[i][Object.keys(fields[i])[0]];
            if(the_field.template_field_uuid !== undefined && the_field.template_field_uuid === field_uuid) {
                if(
                    the_field.files !== undefined
                    && the_field.files[0] !== undefined
                    && the_field.files[0].href !== undefined
                ) {
                    // console.log('Getting file: ', the_field.files[0].href)
                    return the_field.files[0].href;
                }
                if(the_field.value !== undefined) {
                    return the_field.value.toString().replace(/'/g, "\\'");
                }
                else if(the_field.tags !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.tags.length; j++) {
                        output += the_field.tags[j].id + ' ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output;
                }
                else if(the_field.values !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.values.length; j++) {
                        output += the_field.values[j].name + ', ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output;
                }
                else {
                    return '';
                }
            }
            else if(the_field.field_uuid !== undefined && the_field.field_uuid === field_uuid) {
                if(
                    the_field.files !== undefined
                    && the_field.files[0] !== undefined
                    && the_field.files[0].href !== undefined
                ) {
                    // console.log('Getting file 2: ', the_field.files[0])
                    return the_field.files[0].href;
                }
                if(the_field.value !== undefined) {
                    return the_field.value.toString().replace(/'/g, "\\'");
                }
                else if(the_field.tags !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.tags.length; j++) {
                        output += the_field.tags[j].id + ' ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else if(the_field.values !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.values.length; j++) {
                        output += the_field.values[j].name + ', ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else {
                    return '';
                }
            }
        }
    }
     */
    if(
        record !== undefined
        && record['fields_' + record.database_uuid] !== undefined
        && record['fields_' + record.database_uuid].length > 0
    ) {
        let fields = record['fields_' + record.database_uuid];
        for(let i = 0; i < fields.length; i++) {
            let the_field = fields[i][Object.keys(fields[i])[0]];
            if(the_field.field_uuid !== undefined && the_field.field_uuid == field_uuid) {
                if(the_field.files !== undefined && the_field.files[0].href !== undefined) {
                    return the_field.files[0].href;
                }
                if(the_field.value !== undefined) {
                    return the_field.value.toString().replace(/'/g, "\\'");
                }
                else if(the_field.tags !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.tags.length; j++) {
                        output += the_field.tags[j].id + ' ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else if(the_field.values !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.values.length; j++) {
                        output += the_field.values[j].name + ', ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else {
                    return '';
                }
            }
            else if(the_field.field_uuid !== undefined && the_field.field_uuid == field_uuid) {
                if(the_field.files !== undefined && the_field.files[0].href !== undefined) {
                    return the_field.files[0].href;
                }
                if(the_field.value !== undefined) {
                    return the_field.value.toString().replace(/'/g, "\\'");
                }
                else if(the_field.tags !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.tags.length; j++) {
                        output += the_field.tags[j].id + ' ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else if(the_field.values !== undefined) {
                    let output = '';
                    for(let j = 0; j < the_field.values.length; j++) {
                        output += the_field.values[j].name + ', ';
                    }
                    output = output.replace(/,\s$/, '');
                    return output.trim();
                }
                else {
                    return '';
                }
            }
        }
    }
    if(
        record !== undefined
        && record['records_' + record.template_uuid] !== undefined
        && record['records_' + record.template_uuid].length > 0
    ) {
        for(let i = 0; i < record['records_' + record.template_uuid].length; i++) {
            let result = await findValue(field_uuid, record['records_' + record.template_uuid][i]);
            if(result !== '') {
                return result;
            }
        }
    }
    if(
        record !== undefined
        && record['records_' + record.database_uuid] !== undefined
        && record['records_' + record.database_uuid].length > 0
    ) {
        for(let i = 0; i < record['records_' + record.database_uuid].length; i++) {
            let result = await findValue(field_uuid, record['records_' + record.database_uuid][i]);
            if(result !== '') {
                return result;
            }
        }
    }
    return '';
}

// Shared client (api_client.js) -- retries dropped connections where that is safe
async function apiCall(api_url, post_data, method) {
    return api.apiCall(api_url, post_data, method, { token: token });
}



app();
