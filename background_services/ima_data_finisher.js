require('./dev_env');  // load .env + relax Node TLS for self-signed dev hosts
/*
 * https://github.com/akeyboardlife/puppeteer-save-svg/blob/master/main.js
 */

/* jshint esversion: 8 */

const api = require('./api_client');
const fs = require('fs');

const bs = require('nodestalker');
const client = bs.Client('127.0.0.1:11300');
const tube = 'odr_ima_data_finisher';

let token = '';

function delay(time) {
    return new Promise(function(resolve) {
        setTimeout(resolve, time)
    });
}

async function app() {
    console.log('IMA Data Finisher Start');
    client.watch(tube).onSuccess(function(tubeName) {
        function resJob() {
            client.reserve().onSuccess(async function(job) {
                // console.log('Reserved (' + Date.now() + '): ' , job);

                // Declared out here so the catch block can re-queue it (with _files_done)
                let data;
                try {
                    // console.log('THE JOB' + job.data);
                    data = JSON.parse(job.data);

                    // console.log('Starting job: ' + job.id);
                    // console.log('Job Data: ', job);

                    // throw Error('Break for debugging.');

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
                            let output_path = data.base_path + '/web/uploads/IMA';
                            if(data._files_done) {
                                // An earlier attempt already moved the files, then lost its
                                //  connection before marking the job complete.  Moving or
                                //  appending them again would lose or duplicate data.
                                console.log('Files already processed; marking the job complete.');
                            }
                            else if(data.ima_update_rebuild) {
                                // move files to be "updates" and update load file with timestamp
                                // Mineral Data
                                let file_data = await readFile(data.mineral_data_filename);
                                console.log('writeFile (A): ' + output_path + '/mineral_data_update.js');
                                await appendFile(output_path + '/mineral_data_update.js', file_data, () => {});

                                // Mineral Name List
                                file_data = await readFile(data.mineral_data_include_filename);
                                console.log('writeFile (A): ' + output_path + '/mineral_names_update.php');
                                await appendFile(output_path + '/mineral_names_update.php', file_data, () => {});

                                // Journal Name List
                                file_data = await readFile(data.mineral_data_journal_filename);
                                console.log('writeFile (A): ' + output_path + '/journal_names_update.php');
                                await appendFile(output_path + '/journal_names_update.php', file_data, () => {});

                                // RRUFF Mineral Name List
                                file_data = await readFile(data.mineral_data_rruff_filename);
                                console.log('writeFile (A): ' + output_path + '/rruff_mineral_names_update.php');
                                await appendFile(output_path + '/rruff_mineral_names_update.php', file_data, () => {});

                                // AMCSD Mineral Name List
                                file_data = await readFile(data.mineral_data_amcsd_filename);
                                console.log('writeFile (A): ' + output_path + '/amcsd_mineral_names_update.php');
                                await appendFile(output_path + '/amcsd_mineral_names_update.php', file_data, () => {});

                                // AMCSD Code List (database_code_amcsd => record uuid).  Absent on a
                                //  job queued before this list existed.  The update file is started
                                //  with "<?php" if no full build has created it yet.
                                if(data.amcsd_codes_filename !== undefined) {
                                    file_data = await readFile(data.amcsd_codes_filename);
                                    if(!fs.existsSync(output_path + '/amcsd_codes_update.php')) {
                                        await writeFile(output_path + '/amcsd_codes_update.php', '<?php \n');
                                    }
                                    console.log('writeFile (A): ' + output_path + '/amcsd_codes_update.php');
                                    await appendFile(output_path + '/amcsd_codes_update.php', file_data);
                                }

                                // Author Names Test
                                file_data = await readFile(data.author_names_filename);
                                console.log('writeFile (A): ' + output_path + '/author_names_update.php');
                                await appendFile(output_path + '/author_names_update.php', file_data, () => {});

                                // Cell Params Data
                                file_data = await readFile(data.cell_params_filename);
                                console.log('writeFile (A): ' + output_path + '/cellparams_data_update.js');
                                await appendFile(output_path + '/cellparams_data_update.js', file_data, () => {});

                                // Paragenetic Modes Data
                                file_data = await readFile(data.paragenetic_modes_filename);
                                console.log('writeFile (A): ' + output_path + '/pm_data_update.js');
                                await appendFile(output_path + '/pm_data_update.js', file_data, () => {});

                                // References Data
                                file_data = await readFile(data.references_filename);
                                console.log('writeFile (A): ' + output_path + '/references_update.js');
                                await appendFile(output_path + '/references_update.js', file_data, () => {});

                                // Master Tag Data
                                await fs.rename(data.master_tag_data_filename, output_path + '/master_tag_data.js', () => {});
                                console.log('writeFile (A): ' + output_path + '/master_tag_data.js');

                                // Paragenetic Modes Tag Data
                                await fs.rename(data.pm_tag_data_filename, output_path + '/pm_tag_data.js', () => {});
                                console.log('writeFile (A): ' + output_path + '/pm_tag_data.js');
                            }
                            else {
                                // replace base files with new ones
                                // let basepath = '/home/rruff/data-publisher/';
                                // record.mineral_data_filename = mineral_data_filename;
                                // record.cell_params_filename = cell_params_filename;
                                // record.references_filename = references_filename;
                                // record.master_tag_data_filename = master_tag_data_filename;

                                // Mineral Data
                                await fs.rename(data.mineral_data_filename, output_path + '/mineral_data.js', () => {});
                                console.log('writeFile: ' + output_path + '/mineral_data.js');
                                await fs.rename(data.mineral_data_include_filename, output_path + '/mineral_names.php', () => {});
                                console.log('writeFile: ' + output_path + '/mineral_names.php');

                                // Journal Names
                                await fs.rename(data.mineral_data_journal_filename, output_path + '/journal_names.php', () => {});
                                console.log('writeFile: ' + output_path + '/journal_names.php');

                                // RRUFF Mineral Names
                                await fs.rename(data.mineral_data_rruff_filename, output_path + '/rruff_mineral_names.php', () => {});
                                console.log('writeFile: ' + output_path + '/rruff_mineral_names.php');

                                // AMCSD Mineral Names
                                await fs.rename(data.mineral_data_amcsd_filename, output_path + '/amcsd_mineral_names.php', () => {});
                                console.log('writeFile: ' + output_path + '/amcsd_mineral_names.php');

                                // AMCSD Codes (database_code_amcsd => record uuid)
                                if(data.amcsd_codes_filename !== undefined) {
                                    await fs.rename(data.amcsd_codes_filename, output_path + '/amcsd_codes.php', () => {});
                                    console.log('writeFile: ' + output_path + '/amcsd_codes.php');
                                }

                                // Author Names
                                await fs.rename(data.author_names_filename, output_path + '/author_names.php', () => {});
                                console.log('writeFile: ' + output_path + '/author_names.php');


                                // Cell Params Data
                                await fs.rename(data.cell_params_filename, output_path + '/cellparams_data.js', () => {});
                                console.log('writeFile: ' + output_path + '/cellparams_data.js');

                                // Cell Params Data
                                await fs.rename(data.paragenetic_modes_filename, output_path + '/pm_data.js', () => {});
                                console.log('writeFile: ' + output_path + '/pm_data.js');

                                // References Data
                                await fs.rename(data.references_filename, output_path + '/references.js', () => {});
                                console.log('writeFile: ' + output_path + '/references.js');

                                // Master Tag Data
                                await fs.rename(data.master_tag_data_filename, output_path + '/master_tag_data.js', () => {});
                                console.log('writeFile: ' + output_path + '/master_tag_data.js');

                                // Paragenetic Modes Tag Data
                                await fs.rename(data.pm_tag_data_filename, output_path + '/pm_tag_data.js', () => {});
                                console.log('writeFile: ' + output_path + '/pm_tag_data.js');

                                // Delete tmp files
                                // await deleteTmpFiles(data);

                                // Overwrite existing update files with empty files
                                await writeFile(output_path + '/mineral_data_update.js', '');
                                await writeFile(output_path + '/mineral_names_update.php', '<?php \n');
                                await writeFile(output_path + '/author_names_update.php', '<?php \n');
                                await writeFile(output_path + '/journal_names_update.php', '<?php \n');
                                await writeFile(output_path + '/rruff_mineral_names_update.php', '<?php \n');
                                await writeFile(output_path + '/amcsd_mineral_names_update.php', '<?php \n');
                                if(data.amcsd_codes_filename !== undefined) {
                                    await writeFile(output_path + '/amcsd_codes_update.php', '<?php \n');
                                }
                                await writeFile(output_path + '/cellparams_data_update.js', '');
                                await writeFile(output_path + '/references_update.js', '');
                                await writeFile(output_path + '/master_tag_data_update.js', '');


                            }
                            // From here on a retry must only mark the job complete
                            data._files_done = true;

                            // Mark complete using update job
                            // console.log('Updating Job:', data.api_create_job_url);
                            tracked_job.completed = 1;
                            tracked_job = await apiCall(data.api_create_job_url, { 'job':  tracked_job}, 'PUT');
                            // console.log('Tracked Job: ', tracked_job);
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
                    //  back (with _files_done, if the files were already moved)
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

async function deleteTmpFiles(data) {
    // Job not found - delete tmp file
    console.log('Deleting temp files.');
    try {
        await fs.exists(data.mineral_data_filename, async (exists) => {
            if (exists) {
                await fs.rm(data.mineral_data_filename);
            }
        });
    
        // Cell Params Data
        await fs.exists(data.data.cell_params_filename, async (exists) => {
            if (exists) {
                await fs.rm(data.cell_params_filename);
            }
        });
    
        // References Data
        await fs.exists(data.references_filename, async (exists) => {
            if (exists) {
                await fs.rm(data.references_filename);
            }
        });
    
        // Master Tag Data
        await fs.exists(data.master_tag_data_filename, async (exists) => {
            if (exists) {
                await fs.rm(data.master_tag_data_filename);
            }
        });
    }
    catch (e) {
        console.log('Temp file deletion error');
    }
}

const sleep = (delay) => new Promise((resolve) => setTimeout(resolve, delay));

async function readFile(file_path) {
    try {
        const data = fs.readFileSync(file_path,
            { encoding: 'utf8', flag: 'r' });
        return data;
    } catch (err) {
        console.log(err);
        return '';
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

async function writeFile(file_name, content) {
    try {
        fs.writeFileSync(file_name, content);
        // file written successfully
    } catch (err) {
        console.log(err);
    }
}

// Shared client (api_client.js) -- retries dropped connections where that is safe
async function apiCall(api_url, post_data, method) {
    return api.apiCall(api_url, post_data, method, { token: token });
}

app();
