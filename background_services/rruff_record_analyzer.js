require('./dev_env');  // load .env + relax Node TLS for self-signed dev hosts
const redact = require('./redact');  // keep credentials out of the logs
/*
 * https://github.com/akeyboardlife/puppeteer-save-svg/blob/master/main.js
 */

/* jshint esversion: 8 */

const api = require('./api_client');
const fs = require('fs');
const { execSync } = require('child_process');
const bs = require('nodestalker');
// TODO Probably don't need these
// Will just query all changed RRUFF records ???
const client = bs.Client('127.0.0.1:11300');
const rruff_record_analyzer_tube = 'odr_rruff_record_analyzer';

// Post changed file to file builder using this tube
const file_builder_client = bs.Client('127.0.0.1:11300');
const file_builder_tube = 'odr_rruff_file_builder';

const rruff_file_finisher_client = bs.Client('127.0.0.1:11300');
const rruff_file_finisher_tube = 'odr_rruff_file_finisher';

let token = '';

// RRUFF_FILE_ONLY (background_services/.env, dev only): a comma-separated list of the exports
//  to build, e.g. "hi_res" or "reference_pdfs".  Unset: everything.
const only_exports = (process.env.RRUFF_FILE_ONLY || '').split(',').map(s => s.trim()).filter(Boolean);
function exportWanted(name) {
    return only_exports.length === 0 || only_exports.indexOf(name) !== -1;
}

// Reference PDFs are staged here (see rruff_file_builder.js)
const reference_pdf_path = '/home/rruff/data-publisher/app/rruff_files/reference_pdfs';

/**
 * Full rebuild: deletes staged reference PDFs whose reference is no longer in the list (deleted,
 * or no longer visible to the build's account).  The file names end in the record uuid.
 */
function pruneReferencePdfs(record_uuids) {
    let keep = new Set(record_uuids);
    let removed = 0;
    for(let dir of listDirs(reference_pdf_path + '/all').concat([reference_pdf_path + '/public'])) {
        if(!fs.existsSync(dir)) continue;
        for(let name of fs.readdirSync(dir)) {
            let m = name.match(/_([0-9a-f]{20,40})(?:_[0-9a-f]+)?\.[A-Za-z0-9]+$/);
            if(m && !keep.has(m[1])) {
                fs.unlinkSync(dir + '/' + name);
                removed++;
            }
        }
    }
    console.log('Reference PDFs of references no longer listed: removed ' + removed);
}

function listDirs(parent) {
    if(!fs.existsSync(parent)) return [];
    return fs.readdirSync(parent, { withFileTypes: true })
        .filter(e => e.isDirectory())
        .map(e => parent + '/' + e.name);
}

function delay(time) {
    return new Promise(function(resolve) {
        setTimeout(resolve, time);
    });
}

/**
 * Recursively clear all files from a directory while keeping directory structure intact
 * @param {string} dirPath - The directory path to clear
 */
function clearFilesRecursive(dirPath) {
    if (!fs.existsSync(dirPath)) {
        return;
    }

    const entries = fs.readdirSync(dirPath, { withFileTypes: true });

    for (let entry of entries) {
        const fullPath = dirPath + '/' + entry.name;

        if (entry.isDirectory()) {
            // Recursively clear files in subdirectory
            clearFilesRecursive(fullPath);
        } else {
            // Delete file
            console.log('  Deleting file: ', fullPath);
            fs.unlinkSync(fullPath);
        }
    }
}

/**
 * Clear all files from an array of directory paths
 * @param {string} basePath - The base path for all directories
 * @param {Array<string>} folders - Array of relative folder paths
 */
function clearFilesFromDirectories(basePath, folders) {
    console.log('Clearing files from directories...');
    let fileCount = 0;

    for (let folder of folders) {
        let fullPath = basePath + folder;
        console.log('Processing directory: ', fullPath);

        if (fs.existsSync(fullPath)) {
            const entriesBefore = fs.readdirSync(fullPath, { withFileTypes: true });
            const filesBefore = entriesBefore.filter(e => e.isFile()).length;

            clearFilesRecursive(fullPath);
            fileCount += filesBefore;

            console.log('  Cleared ' + filesBefore + ' file(s)');
        } else {
            console.log('  Directory does not exist, skipping');
        }
    }

    console.log('Finished clearing ' + fileCount + ' total file(s) from ' + folders.length + ' directories');
}

async function app() {
    console.log('RRUFF File Builder Start');
    client.watch(rruff_record_analyzer_tube).onSuccess(function() {
        function resJob() {
            client.reserve().onSuccess(
                async function(job) {
                // console.log('Reserved (' + Date.now() + '): ' , job);

                // Declared out here so the catch block can see whether jobs were queued
                let data;
                try {
                    // console.log("THE JOB"  + job.data);
                    data = JSON.parse(job.data);

                    console.log('Starting job: ' + job.id);
                    console.log('Job Data: ', redact(job));

                    // Login/get token
                    console.log('API URL: ', data.api_login_url);
                    let post_data = {
                        'username': data.api_user,
                        'password': data.api_key
                    };
                    let login_token = await apiCall(data.api_login_url, post_data, 'POST');
                    token = login_token.token;

                    // Create tracked Job


                    // If update, let's clear all files sin

                    /*

                    {
                        "id": 0,
                        "job_type": "ima_update",
                        "target_entity": "ima_page",
                        "additional_data":
                        "none",
                        "total": 755
                    }

                     */

                    // Initialize extension for temp files
                    let tmp_file_extension = Date.now();

                    let new_job = {
                        'job': {
                            'id': 0,
                            'job_type': 'rruff_file_update',
                            'target_entity': 'rruff_files',
                            'additional_data': tmp_file_extension,
                            'total': 99999999
                        }
                    };

                    console.log('Creating Job:', data.api_create_job_url);
                    let tracked_job = await apiCall(data.api_create_job_url, new_job, 'POST');
                    console.log('Tracked Job ID: ', tracked_job.id);


                    /*
                       API TEST API TEST
                     */
                    /*
                    {
                        "ima_uuid":"0f59b751673686197f49f4e117e9",
                        "cell_params_uuid":"a85a97461686ef3dfe77e14e2209",
                        "mineral_data":"web\\/uploads\\/mineral_data.js",
                        "cell_params":"web\\/uploads\\/cell_params.js",
                        "cell_params_range":"web\\/uploads\\/cell_params_range.js",
                        "cell_params_synonyms":"web\\/uploads\\/cell_params_synonyms.js",
                        "tag_data":"web\\/uploads\\/master_tag_data.js",
                        "ima_url":"\\/\\/BASE_URL\\/odr_rruff",
                        "cell_params_url":"\\/\\/BASE_URL\\/odr_rruff"
                     }
                     */
                    let basepath = '/home/rruff/data-publisher/';

                    let file_basepath = '/home/rruff/data-publisher/app/rruff_files/';
                    let folder_array = [
                        'raman/excellent_oriented/',
                        'raman/fair_oriented/',
                        'raman/ignore_oriented/',
                        'raman/ignore_unoriented/',
                        'raman/poor_oriented/',
                        'raman/unrated_oriented/',
                        'raman/excellent_unoriented/',
                        'raman/fair_unoriented/',
                        'raman/lr-raman/',
                        'raman/poor_unoriented/',
                        'raman/unrated_unoriented/',

                        'powder/dif/',
                        'powder/reference_pdf/',
                        'powder/refinement_data/',
                        'powder/refinement_output_data/',
                        'powder/xy_processed/',
                        'powder/xy_raw/',

                        'infrared/processed/',
                        'infrared/raw/',

                        'chemistry/microprobe_data/',
                        'chemistry/reference_pdf/',

                        // Sample images: cleared too, so images of a sample that is no longer
                        //  public (or was deleted) don't stay in rruff_good_images.zip
                        'rruff_good_images/'
                    ];



                    // Get RRUFF Records
                    let is_update = false;
                    if(data.full_rruff_url.match(/999999$/)) {
                        // This is an update - calculate time since last update
                        is_update = true;
                        console.log('Checking last_updated.txt');
                        let stats = fs.statSync(
                            file_basepath + 'last_updated.txt'
                        );
                        let mtime = stats.mtime.getTime();

                        // TODO Remove the hardcoded time
                        data.full_rruff_url = data.full_rruff_url.replace(/99999999/,mtime);
                        if(data.references_url) {
                            data.references_url = data.references_url.replace(/99999999/,mtime);
                        }
                        console.log('Updating files modified since: ' + mtime);

                        // Need to add a specific call to get deleted files (include deleted somehow)
                        // Then delete files as initial step - just check in every directory and delete if exist
                        // Then parse through modified rruff records using existing logic.
                        // Can we do this as part of startup - probably should in case new files have the same name

                        // Get all the modified files
                        // /dataset/{datatype_uuid}/deleted_files/{recent}
                        data.rruff_modified_files_url = data.rruff_modified_files_url.replace(/99999999/,mtime);
                        console.log('Modified Files: ', data.rruff_modified_files_url);
                        let rruff_modified_files = await loadPage(data.rruff_modified_files_url);
                        // console.log('Modified File Count: ', rruff_modified_files);
                        console.log('Modified File Count: ', rruff_modified_files.files.length);
                        for(let i = 0; i < rruff_modified_files.files.length; i++) {
                            // console.log('RRUFF Modified File: (' + i + '):: ', rruff_modified_files.files[i]);

                            // Check if file exists in any of the directories
                            let fileName = rruff_modified_files.files[i];
                            let fileFound = false;

                            for(let j = 0; j < folder_array.length; j++) {
                                let fullPath = file_basepath + folder_array[j] + fileName;

                                if(fs.existsSync(fullPath)) {
                                    try {
                                        fs.unlinkSync(fullPath);
                                        console.log('File deleted: ' + fullPath);
                                    } catch (err) {
                                        console.error('Error deleting file: ' + fullPath, err);
                                    }
                                    fileFound = true;
                                    break;
                                }
                            }

                            if(!fileFound) {
                                console.log('File not found: ' + fileName);
                            }
                        }
                    }
                    else {
                        console.log('FULL Rebuild Requested.  All files will be deleted.');
                        // Delete all files from the directory paths
                        // We're doing a full rebuild with full downloads of all files
                         clearFilesFromDirectories(file_basepath, folder_array);
                    }

                    console.log('Touching last_updated.txt');
                    // We do this here because we want subsequent launches of this system
                    // to only work on files that were modified after this one launched.
                    // We probably should modify the system to reject a launch or cancel the
                    // previous operation if the system is launched again.
                    await execSync('touch last_updated.txt', {
                        cwd: file_basepath,
                        stdio: 'ignore'
                    });

                    console.log('data.full_rruff_url: ', data.full_rruff_url);
                    let rruff_record_data = await loadPage(data.full_rruff_url);

                    // Note - the number of rruff records could be different than the
                    // number of records that had files deleted.  The RRUFF records that
                    // get analyzed are only public and non-deleted.
                    console.log('RRUFF RECORDS: ', rruff_record_data.records.length);

                    // Determine number of records in job
                    console.log('The Data: ', redact(data))
                    // Push individual jobs to file builder queue
                    let job_count = 0;
                    // Re-running this job from here on would queue every record twice
                    data._jobs_queued = true;
                    await file_builder_client.use(file_builder_tube);
                    for(let i = 0; i < rruff_record_data.records.length; i++) {
                        let record = rruff_record_data.records[i];
                        record.api_user = data.api_user;
                        record.api_key = data.api_key;
                        record.api_login_url = data.api_login_url;
                        record.api_worker_job_url = data.api_worker_job_url;
                        record.api_job_status_url = data.api_job_status_url;
                        record.tracked_job_id = tracked_job.id;
                        record.file_extension = tmp_file_extension;
                        record.base_path = basepath;
                        record.base_url = data.base_url;

                        // Put it in the tube
                        await file_builder_client.put(JSON.stringify(record));
                        // console.log('RRUFF Record: ', record);
                        // console.log('RRUFF FILE Record Job ID: ', jobId);

                        job_count++;
                    }

                    // Reference PDFs: one job per reference, in the same tube; the builder
                    //  tells them apart by export_type
                    if(data.references_url && exportWanted('reference_pdfs')) {
                        console.log('References: ', data.references_url);
                        let reference_data = await loadPage(data.references_url);
                        let references = (reference_data && Array.isArray(reference_data.records))
                            ? reference_data.records : [];
                        console.log('REFERENCE RECORDS: ', references.length);
                        if(!is_update && references.length > 0) {
                            // Full rebuild (an update lists only the changed references)
                            pruneReferencePdfs(references.map(r => r.unique_id));
                        }
                        for(let i = 0; i < references.length; i++) {
                            let reference = references[i];
                            reference.export_type = 'reference_pdf';
                            reference.api_user = data.api_user;
                            reference.api_key = data.api_key;
                            reference.api_login_url = data.api_login_url;
                            reference.api_worker_job_url = data.api_worker_job_url;
                            reference.api_job_status_url = data.api_job_status_url;
                            reference.tracked_job_id = tracked_job.id;
                            reference.file_extension = tmp_file_extension;
                            reference.base_path = basepath;
                            reference.base_url = data.base_url;
                            await file_builder_client.put(JSON.stringify(reference));
                            job_count++;
                        }
                    }

                    console.log('Job Count: ', job_count);

                    // console.log('Updating Job:', data.api_create_job_url);
                    tracked_job.total = job_count;
                    // The records are queued: if this fails the run has no total and no finisher, so keep
                    //  retrying for longer.  (PUT is safe to repeat.)
                    tracked_job = await api.apiCall(data.api_create_job_url, { 'job':  tracked_job}, 'PUT',
                        { token: token, retryDelays: api.PERSISTENT_RETRY_DELAYS });
                    console.log('Tracked Job: ', tracked_job);


                    // Add job to finisher tube
                    let record = {};
                    record.api_user = data.api_user;
                    record.api_key = data.api_key;
                    record.api_login_url = data.api_login_url;
                    record.api_create_job_url = data.api_create_job_url;
                    record.api_worker_job_url = data.api_worker_job_url;
                    record.api_job_status_url = data.api_job_status_url;
                    record.tracked_job_id = tracked_job.id;
                    record.file_extension = tmp_file_extension;
                    record.base_path = basepath;
                    record.base_url = data.base_url;

                    rruff_file_finisher_client.use(rruff_file_finisher_tube)
                        .onSuccess(
                            () => {
                                rruff_file_finisher_client.put(JSON.stringify(record))
                                    .onSuccess(
                                        (jobId) => {
                                            console.log('RRUFF Record Job ID: ', jobId);
                                        }
                                );
                            }
                        );


                    // throw Error('Break for debugging.');

                    client.deleteJob(job.id).onSuccess(function() {
                        console.log('Deleted [complete] (' + Date.now() + '): ' , job.id);
                        resJob();
                    });
                }
                catch (e) {
                    // TODO need to put job as unfinished - maybe not due to errors
                    console.log('Error occurred: ', e);
                    // A dropped connection before any jobs were queued: put the job back and run it again
                    await api.requeueIfConnectionError(e, client, rruff_record_analyzer_tube, job, data);
                    client.deleteJob(job.id).onSuccess(function() {
                        console.log('Deleted (' + Date.now() + '): ' , redact(job));
                        resJob();
                    });
                }
            });
        }
        resJob();
    });
}

// Shared client (api_client.js) -- retries dropped connections where that is safe
async function apiCall(api_url, post_data, method) {
    return api.apiCall(api_url, post_data, method, { token: token });
}

async function loadPage(page_url) {
    // console.log('Loading page: ', page_url);
    return await apiCall(page_url, '', 'GET');
}


app();
