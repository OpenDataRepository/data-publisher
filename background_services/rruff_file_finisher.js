require('./dev_env');  // load .env + relax Node TLS for self-signed dev hosts
const redact = require('./redact');  // keep credentials out of the logs
/* jshint esversion: 8 */

const api = require('./api_client');
const fs = require('fs');
const { execSync } = require('child_process');
const bs = require('nodestalker');
const client = bs.Client('127.0.0.1:11300');
const tube = 'odr_rruff_file_finisher';

let token = '';

function delay(time) {
    return new Promise(function(resolve) {
        setTimeout(resolve, time)
    });
}

async function app() {
    console.log('RRUFF File Finisher Start');
    client.watch(tube).onSuccess(function(tubeName) {
        function resJob() {
            client.reserve().onSuccess(async function(job) {
                // console.log('Reserved (' + Date.now() + '): ' , job);

                // Declared out here so the catch block can re-queue it (with _files_done)
                let data;
                try {
                    // console.log('THE JOB' + job.data);
                    data = JSON.parse(job.data);

                    console.log('Starting job: ' + job.id);
                    console.log('Job Data: ', redact(job));

                    // throw Error('Break for debugging.');
                    /*
                       API TEST API TEST
                     */

                    // Login/get token
                    // console.log('API URL: ', data.api_login_url);
                    let post_data = {
                        'username': data.api_user,
                        'password': data.api_key
                    };
                    let login_token = await apiCall(data.api_login_url, post_data, 'POST');
                    token = login_token.token;
                    // console.log('Login Token: ', login_token.token);


                    // Check Status of Job
                    // console.log(data.api_job_status_url + ' -- ' + data.tracked_job_id);
                    let status_url = data.api_job_status_url + '/' + data.tracked_job_id + '/1';
                    let tracked_job = await apiCall(status_url, '', 'GET');
                    if(tracked_job && tracked_job.id !== undefined) {
                        // console.log('Tracked Job Status: ', tracked_job);
                        // If total = current - process files & mark complete
                        if(tracked_job.current === tracked_job.total) {
                            // TODO Build Zip Files Here

                            let base_path = '/home/rruff/data-publisher/app/rruff_files';
                            let web_path = '/home/rruff/data-publisher/web/zipped_data_files';

                            let file_objects = {};
                            file_objects['raman/lr-raman'] = 'raman/LR-Raman.zip';
                            file_objects['raman/excellent_oriented'] = 'raman/excellent_oriented.zip';
                            file_objects['raman/excellent_unoriented'] = 'raman/excellent_unoriented.zip';
                            file_objects['raman/fair_oriented'] = 'raman/fair_oriented.zip';
                            file_objects['raman/fair_unoriented'] = 'raman/fair_unoriented.zip';
                            file_objects['raman/poor_oriented'] = 'raman/poor_oriented.zip';
                            file_objects['raman/poor_unoriented'] = 'raman/poor_unoriented.zip';
                            file_objects['raman/unrated_oriented'] = 'raman/unrated_oriented.zip';
                            file_objects['raman/unrated_unoriented'] = 'raman/unrated_unoriented.zip';
                            file_objects['raman/ignore_oriented'] = 'raman/ignore_oriented.zip';
                            file_objects['raman/ignore_unoriented'] = 'raman/ignore_unoriented.zip';

                            file_objects['rruff_good_images'] = 'rruff_good_images.zip';
                            file_objects['chemistry/microprobe_data'] = 'chemistry/Microprobe_Data.zip';
                            file_objects['chemistry/reference_pdf'] = 'chemistry/Reference_PDF.zip';

                            file_objects['infrared/processed'] = 'infrared/Processed.zip';
                            file_objects['infrared/raw'] = 'infrared/RAW.zip';

                            file_objects['powder/dif'] = 'powder/DIF.zip';
                            file_objects['powder/reference_pdf'] = 'powder/Reference_PDF.zip';
                            file_objects['powder/refinement_data'] = 'powder/Refinement_Data.zip';
                            file_objects['powder/refinement_output_data'] = 'powder/Refinement_Output_Data.zip';
                            file_objects['powder/xy_processed'] = 'powder/XY_Processed.zip';
                            file_objects['powder/xy_raw'] = 'powder/XY_RAW.zip';

                            // Hi-Res sample photos: JPEGs, public, one folder per RRUFF ID inside
                            file_objects['hi_res_photos/jpeg'] = 'hi_res_photos/Hi-Res_JPEG.zip';

                            if(data._files_done) {
                                // An earlier attempt already zipped the files, then lost its connection
                                //  before marking the job complete
                                console.log('Files already zipped; marking the job complete.');
                            }
                            else {
                                for(let key of Object.keys(file_objects)) {
                                    let file_name =  web_path + '/' + file_objects[key];
                                    let dir_path = base_path + '/' + key;
                                    console.log('Zipping: ', dir_path, ' to ', file_name);
                                    if(
                                        fs.existsSync(dir_path)
                                        && !isEmpty(dir_path)
                                    ) {
                                        console.log('Zip Start: ', new Date().toISOString() );
                                        // zip won't create the archive's folder
                                        fs.mkdirSync(require('path').dirname(file_name), { recursive: true });
                                        // && fs.lstatSync(dir_path).isDirectory()
                                        try {
                                            // -x: never put a half-downloaded .part file in an archive
                                            await execSync('zip -FSr ' + file_name  + ' * -x "*.part"', {
                                                cwd: dir_path,
                                                stdio: 'ignore'
                                            });
                                        }
                                        catch (e) {
                                            if(e.status !== 12) {
                                                console.log('Error occurred: ', e);
                                            }
                                        }
                                        console.log('Zip End: ', new Date().toISOString() );
                                    }
                                }
                            }
                            // Hi-Res Photoshop files: PRIVATE (most aren't public), one archive
                            //  per RRUFF ID group -- hi_res_photoshop/R0605/... becomes
                            //  Hi-Res_Photoshop_R0605.zip, 4-16 GB each -- outside the web root
                            if(!data._files_done) {
                                zipGroups(
                                    base_path + '/hi_res_photoshop',
                                    '/home/rruff/data-publisher/app/rruff_private_archives/hi_res_photoshop',
                                    'Hi-Res_Photoshop_'
                                );
                            }
                            // Reference PDFs (rruff_file_builder.js): the public ones in one public
                            //  zip; all of them, public or not, in PRIVATE archives of 1,000
                            //  Reference IDs each -- reference_pdfs/all/00000-00999/ becomes
                            //  Reference_PDFs_00000-00999.zip
                            if(!data._files_done) {
                                zipFolder(
                                    base_path + '/reference_pdfs/public',
                                    web_path + '/reference_pdfs/Reference_PDFs.zip'
                                );
                                zipGroups(
                                    base_path + '/reference_pdfs/all',
                                    '/home/rruff/data-publisher/app/rruff_private_archives/reference_pdfs',
                                    'Reference_PDFs_'
                                );
                            }

                            // From here on a retry must only mark the job complete
                            data._files_done = true;

                            // Mark complete using update job
                            tracked_job.completed = 1;
                            tracked_job = await apiCall(data.api_create_job_url, { 'job':  tracked_job}, 'PUT');
                            console.log('Tracked Job: ', tracked_job.total);
                        }
                        else {
                            client.use(tube)
                                .onSuccess(
                                    (tubeName) => {
                                        // This check got through; connection retries start over
                                        delete data._connection_retries;
                                        if(data.counter === undefined) {
                                            data.counter = 1;
                                        }
                                        else {
                                            data.counter++;
                                        }
                                        // Limit to 50000s of run time 10000 count @5s each
                                        if(data.counter < 10000) {
                                            client.put(JSON.stringify(data),1,5).onSuccess((jobId) => {
                                                console.log('IMA Job Finisher ID: ', jobId);
                                            });
                                        }
                                    }
                                );
                        }
                        // Delete Job - Complete or re-queued
                        client.deleteJob(job.id).onSuccess(function(del_msg) {
                            console.log('Deleted 2 (' + Date.now() + '): ' , job.id);
                            resJob();
                        });
                    }
                    else {
			            // TODO Figure out why deleting causes node.fs error/crash
                        // await deleteTmpFiles(data);

                        // throw Error and delete beanstalk job
			            console.log('Throwing not found error');
                        throw('Job not found.');
                    }
                }
                catch (e) {
                    console.log('Error occurred: ', e);
                    // A dropped connection is not a reason to abandon the build: put the job
                    //  back (with _files_done, if the files were already zipped)
                    await api.requeueIfConnectionError(e, client, tube, job, data);
                    client.deleteJob(job.id).onSuccess(function(del_msg) {
                        console.log('Deleted 1 (' + Date.now() + '): ' , job.id);
                        resJob();
                    });
                }
            });
        }
        resJob();
    });
}

const sleep = (delay) => new Promise((resolve) => setTimeout(resolve, delay));

// Shared client (api_client.js) -- retries dropped connections where that is safe
async function apiCall(api_url, post_data, method) {
    return api.apiCall(api_url, post_data, method, { token: token });
}

/**
 * Zips everything in dir_path into file_name (made to match: -FS drops files no longer there).
 * "." rather than "*": a folder of 20,000 files is too long a command line.
 */
function zipFolder(dir_path, file_name) {
    if(!fs.existsSync(dir_path) || isEmpty(dir_path)) return;
    console.log('Zipping: ', dir_path, ' to ', file_name);
    console.log('Zip Start: ', new Date().toISOString() );
    fs.mkdirSync(require('path').dirname(file_name), { recursive: true });
    try {
        execSync('zip -FSr ' + file_name + ' . -x "*.part"', { cwd: dir_path, stdio: 'ignore' });
    }
    catch (e) {
        if(e.status !== 12) {
            console.log('Error occurred: ', e);
        }
    }
    console.log('Zip End: ', new Date().toISOString() );
}

/**
 * Zips each group folder under staged_dir into <archive_dir>/<prefix><group>.zip, and removes
 * archives whose group folder is gone.
 */
function zipGroups(staged_dir, archive_dir, prefix) {
    if(!fs.existsSync(staged_dir)) return;
    fs.mkdirSync(archive_dir, { recursive: true });

    let groups = fs.readdirSync(staged_dir).filter(function(name) {
        return /^[A-Za-z0-9_.-]+$/.test(name)
            && fs.statSync(staged_dir + '/' + name).isDirectory()
            && !isEmpty(staged_dir + '/' + name);
    });
    for(let group of groups) {
        zipFolder(staged_dir + '/' + group, archive_dir + '/' + prefix + group + '.zip');
    }

    for(let archive of fs.readdirSync(archive_dir)) {
        if(archive.indexOf(prefix) !== 0 || !/\.zip$/.test(archive)) continue;
        let group = archive.substring(prefix.length, archive.length - 4);
        if(groups.indexOf(group) === -1) {
            console.log('Removing archive for a group that no longer has files: ', archive);
            fs.unlinkSync(archive_dir + '/' + archive);
        }
    }
}

/*
  Is directory empty?
 */
function isEmpty(path) {
    return fs.readdirSync(path).length === 0;
}

app();
