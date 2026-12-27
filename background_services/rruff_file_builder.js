require('./dev_env');  // load .env + relax Node TLS for self-signed dev hosts
const api = require('./api_client');
const fs = require('fs');
const fg = require('fast-glob');
const path = require('path');

const { exec, execFile } = require('child_process');
const bs = require('nodestalker');
const client = bs.Client('127.0.0.1:11300');
const tube = 'odr_rruff_file_builder';
const Memcached = require("memcached-promise");

let memcached_client;
let token = '';
let base_fs_path = '/home/rruff/data-publisher/app/rruff_files';
let base_we_path = '/home/rruff/data-publisher/web/zipped_data_files';

function delay(time) {
    return new Promise(function (resolve) {
        setTimeout(resolve, time)
    });
}

/**
 * Check if a file exists and is up to date compared to the file_updated timestamp
 * @param {string} filePath - The path to the file to check
 * @param {string} fileUpdated - The updated timestamp from metadata
 * @returns {boolean} - True if file exists and is up to date, false otherwise
 */
function isFileUpToDate(filePath, fileUpdated) {
    try {
        const stats = fs.statSync(filePath);
        const fileModTime = new Date(stats.mtime);
        const fileUpdatedDate = new Date(fileUpdated);

        console.log('Checking file: ', filePath);
        console.log('  File modification time: ', fileModTime.toISOString());
        console.log('  Metadata updated time:  ', fileUpdatedDate.toISOString());

        if (fileModTime >= fileUpdatedDate) {
            // File exists and is up to date
            console.log('  Result: File is up to date, keeping existing file');
            return true;
        } else {
            console.log('  Result: File is outdated, will re-download');
            return false;
        }
    } catch (error) {
        // File doesn't exist or can't be accessed
        console.log('Checking file: ', filePath);
        console.log('  Result: File does not exist or cannot be accessed, will download');
        return false;
    }
}

async function app() {
    memcached_client = new Memcached('localhost:11211', {retries: 10, retry: 10000, remove: false});

    console.log('RRUFF FILE Builder Start');
    client.watch(tube).onSuccess(function (data) {
        function resJob() {
            client.reserve().onSuccess(async function (job) {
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
                            // console.log('Using token: ' + token_object.token);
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
                        await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'RRUFF_FILE_', record, token);
                        client.deleteJob(job.id).onSuccess(function(del_msg) {
                            resJob();
                        });
                        return;
                    }

                    // A reference (queued by rruff_record_analyzer.js), not a sample
                    if(record.export_type === 'reference_pdf') {
                        if(exportWanted('reference_pdfs')) {
                            let reference_data = await loadPage(
                                record.base_url + '/api/v5/dataset/record/' + record.unique_id
                            );
                            await processReferencePdf(reference_data, record.base_url);
                        }
                        record._output_done = true;
                        await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'RRUFF_FILE_', record, token);
                        client.deleteJob(job.id).onSuccess(function(del_msg) {
                            resJob();
                        });
                        return;
                    }

                    /*
                        path: ^/api/{version}/dataset/record/{record_uuid}
                     */
                    let record_url = record.base_url + '/api/v5/dataset/record/' + record.unique_id;
                    let record_data = await loadPage(record_url);

                    // A non-public sample goes in no public export, even when the builder's
                    //  account can see it.  Its Photoshop files still go in the private archive.
                    let sample_public = api.isPublicRecord(record_data);
                    if(!sample_public) {
                        console.log('Non-public sample ' + record.unique_id + ': public exports skipped');
                    }

                    // Only process if record UUID is in this set:
                    // Process Sample Images for All Records
                    if(!hi_res.only && sample_public) {
                        await processSampleImages(record_data);
                    }

                    // The job's base url: "record" is reused for child records in the loop below
                    let job_base_url = record.base_url;

                    // If found print record data
                    for(let i = 0; i < record_data['records_' + record_data.template_uuid].length; i++) {

                        let child_record = record_data['records_' + record_data.template_uuid][i];
                        // console.log('Child Record: ', child_record.template_uuid);
                        let record = undefined;

                        // Hi-Res sample photos (a linked database, not a template child, so
                        //  it's recognised by its own database uuid)
                        if(child_record !== undefined && child_record.database_uuid === hi_res.database_uuid
                            && exportWanted('hi_res')
                        ) {
                            await processHiResPhotos(child_record, job_base_url,
                                sample_public && api.isPublicRecord(child_record));
                        }
                        // RRUFF_FILE_ONLY set (dev): none of the other sample exports
                        if(hi_res.only) {
                            continue;
                        }
                        // Everything below goes in public zips: public records only
                        if(!sample_public || !api.isPublicRecord(child_record)) {
                            continue;
                        }

                        // RAMAN FILES
                        if(child_record !== undefined
                            && child_record.template_uuid === template_uuids['raman_child']
                        ) {
                            // Maybe do a search here?
                            let raman_record = child_record;
                            // console.log('RAMAN Record found');
                            if(raman_record['records_' + raman_record.template_uuid] !== undefined) {
                                for(let j= 0; j < raman_record['records_' + raman_record.template_uuid] .length; j++) {
                                    // console.log('RAMAN Child Record: ', raman_record['records_' + raman_record.template_uuid][j].template_uuid);
                                    if(raman_record['records_' + raman_record.template_uuid][j].template_uuid === template_uuids['raman_file_record']) {
                                        // Maybe do a search here?
                                        // console.log('RAMAN Record found');
                                        let raman_file_record = raman_record['records_' + raman_record.template_uuid][j];
                                        if(api.isPublicRecord(raman_file_record)) {
                                            await processRamanFiles(raman_file_record);
                                        }
                                    }
                                }
                            }
                        }

                        //  BROAD SCAN RAMAN FILES
                        if(child_record !== undefined
                            && child_record.template_uuid === template_uuids['broad_scan_raman_child']
                        ) {
                            // Maybe do a search here?
                            let raman_record = child_record;
                            console.log('BROAD SCAN RAMAN Record found');
                            if(raman_record['records_' + raman_record.template_uuid] !== undefined) {
                                for(let j= 0; j < raman_record['records_' + raman_record.template_uuid] .length; j++) {
                                    console.log('BROAD SCAN RAMAN Child Record: ', raman_record['records_' + raman_record.template_uuid][j].template_uuid);
                                    if(raman_record['records_' + raman_record.template_uuid][j].template_uuid === template_uuids['raman_broad_scan_file_record']) {
                                        // Maybe do a search here?
                                        // console.log('RAMAN Record found');
                                        let raman_file_record = raman_record['records_' + raman_record.template_uuid][j];
                                        if(api.isPublicRecord(raman_file_record)) {
                                            await processRamanFiles(raman_file_record);
                                        }
                                    }
                                }
                            }
                        }

                        // Powder Files
                        record = await findRecordByTemplateUUID(
                            child_record['records_' + child_record.template_uuid],
                            template_uuids['powder_child']
                        );
                        if(record !== undefined && api.isPublicRecord(record)) {
                            await processFiles(record);
                        }

                        // Chemistry Files
                        if(child_record.template_uuid === template_uuids['chemistry_child']) {
                            // console.log('Chemistry Child Record: ', child_record.template_uuid);
                            await processFiles(child_record);
                        }

                        // Infrared Files
                        record = await findRecordByTemplateUUID(
                            child_record['records_' + child_record.template_uuid],
                            template_uuids['infrared_child']
                        );
                        if(record !== undefined && api.isPublicRecord(record)) {
                            await processFiles(record);
                        }
                    }

                    // Output written: from here on a retry only reports progress
                    record._output_done = true;
                    let worker_job = await api.postWorkerJob(record.api_worker_job_url, record.tracked_job_id, 'RRUFF_FILE_', record, token);
                    // console.log('Worker Job: ', worker_job);

                    client.deleteJob(job.id).onSuccess(function (del_msg) {
                        // console.log('Deleted (' + Date.now() + '): ' , job);
                        resJob();
                    });
                } catch (e) {
                    // TODO need to put job as unfinished - maybe not due to errors
                    console.log('Error occurred: ', e);
                    // A dropped connection: put the job back rather than lose this record.
                    //  Anything else is a problem with the record: log it and count it as done,
                    //  so the run still finishes.
                    if(!await api.requeueIfConnectionError(e, client, tube, job, record)) {
                        await api.skipInvalidRecord(e, job, record, 'RRUFF_FILE_', token, tube);
                    }
                    // Depending on Error we might want to retry
                    // I.E. Expired token jobs should not be deleted
                    client.deleteJob(job.id).onSuccess(function (del_msg) {
                        // console.log('Deleted (' + Date.now() + '): ' , job);
                        console.log('Deleted (' + Date.now() + '): ', job.id);
                        resJob();
                    });
                }
            });
        }

        resJob();
    });
}

let template_uuids = [];

/*
    RRUFF Image UUID
 */
template_uuids['sample_image'] = 'b571f4738325b415195f432f9625';

/*
    Chemistry Related UUIDs
 */
template_uuids['chemistry_child'] = '73fd47e51616fde8f5e631cada3e';
template_uuids['microprobe_data'] = 'b4869fd388927e4e914f6110a892';

/*
    Powder Diffraction Related UIUDs
 */
template_uuids['powder_child'] = '0deb8003323a661950be48c857bb';
template_uuids['dif_file'] = 'eeef0e5f2639f24107384feeeff7';
template_uuids['cell_data'] = '694056249e7e85dd72a013583526';
template_uuids['cell_output_data'] = 'da3ff31e42afa697698b1efb5bfb';
template_uuids['xy_processed'] = '3939ba3db557ba05d45746f95caf';
template_uuids['xy_raw'] = '092cd44d3be544beda329b002884';
template_uuids['infrared_child'] = 'da0a4296f349ba9b2999e594a311';
template_uuids['infrared_raw'] = '9980ce944fc65a5622e4b0ef6f12';
// template_uuids['xy_processed'] = '092cd44d3be544beda329b002884';

/*
    RAMAN Related UUIDs
 */
template_uuids['raman_child'] = 'a11404296e003a3c5677fe5c5c71';
template_uuids['raman_file_record'] = 'd5634cdabb04b3e771c072afe5b4';
template_uuids['raw_raman_file'] = '9cf77fe1d4068f96c1f7b182bab2';
template_uuids['processed_raman_file'] = '87c62d2fb2edf24842de7eba2106';

template_uuids['broad_scan_raman_child'] = '6a525a1868d7eef32e30e586dc74';
template_uuids['raman_broad_scan_file_record'] = '6a2ac522a7798625593023855b40';
template_uuids['raw_broad_scan_raman_file'] = '1478c4188a1dca0e817aa820243e';
template_uuids['processed_broad_scan_raman_file'] = 'dd805d174cda22a92f1238ae16d5';

/*
    Hi-Res sample photos (database "Hi-Res sample photos", linked from RRUFF Samples)

    Not made from a template, so its records have an empty template_uuid and their fields are
    under fields_<database uuid>; the fields are matched on their own field_uuid.

    - JPEGs ("Image Files", ~3,000, ~18 GB, public): staged in hi_res_photos/jpeg/<RRUFF ID>/,
      zipped into the public zipped_data_files/hi_res_photos/Hi-Res_JPEG.zip.  Public files only.
    - Photoshop files (~2,950, ~153 GB, almost none public): staged in
      hi_res_photoshop/<first 5 of the RRUFF ID>/<RRUFF ID>/ (R0605/R060512/...), zipped into one
      PRIVATE archive per group (rruff_file_finisher.js), so non-public files are included and
      downloaded through the API with the builder's token.

    Settings in background_services/.env, for trying it out on a dev box (unset on production):
      HI_RES_SAMPLE_LIMIT=50     stage at most that many files of each kind
      REFERENCE_PDF_LIMIT=50     stage at most that many reference PDFs
      RRUFF_FILE_ONLY=hi_res     build only the exports listed (comma-separated: hi_res,
                                 reference_pdfs); every other RRUFF export (sample images,
                                 Raman, powder...) is skipped
 */
const only_exports = (process.env.RRUFF_FILE_ONLY || '').split(',').map(s => s.trim()).filter(Boolean);
function exportWanted(name) {
    return only_exports.length === 0 || only_exports.indexOf(name) !== -1;
}

const hi_res = {
    database_uuid: '354471fc9067d3a221ae8ca58d7e',
    rruff_id_field: 'f365cd34810606dd8a086398a047',
    kinds: {
        // "Image Files"
        '47246ae5250330c42dbab3c89827': { folder: 'hi_res_photos/jpeg', grouped: false, include_non_public: false },
        // "Photoshop files"
        'ea5b9db79992852c8f9501f67287': { folder: 'hi_res_photoshop', grouped: true, include_non_public: true },
    },
    sample_limit: parseInt(process.env.HI_RES_SAMPLE_LIMIT || '0', 10) || 0,
    // RRUFF_FILE_ONLY set: the sample exports other than Hi-Res are skipped
    only: only_exports.length > 0,
};

/*
    Reference PDFs (database "References", not linked from the samples: rruff_record_analyzer.js
    queues every reference as its own job, export_type 'reference_pdf')

    Every reference's "File" PDF, public or not, is staged in reference_pdfs/all/<group>/, where
    <group> is a block of 1,000 Reference IDs (00000-00999, 01000-01999...).  When the PDF and its
    reference are both public it is also hard-linked (no second copy on disk) into
    reference_pdfs/public/.  rruff_file_finisher.js zips:
      public/       -> the public zipped_data_files/reference_pdfs/Reference_PDFs.zip
      all/<group>/  -> PRIVATE rruff_private_archives/reference_pdfs/Reference_PDFs_<group>.zip
    Non-public PDFs are downloaded through the API with the builder's token.

    File name: <Reference ID>_<original name>_<article title, 80 characters>_<record uuid>.pdf
    The record uuid keeps every name unique, and finds a reference's old copies when its PDF,
    title or Reference ID changes.
 */
const reference_pdfs = {
    file_field: '24f66484dac4d59f6b6048b0ced2',          // "File" (template field uuids)
    title_field: 'dbf1b342812f12c1b750b036b201',         // "Article Title"
    reference_id_field: '72a950a4705a83547020834a1ce8',  // "Reference ID"
    group_size: 1000,
    title_length: 80,
    limit: parseInt(process.env.REFERENCE_PDF_LIMIT || '0', 10) || 0,
};

/**
 * Letters, digits and hyphens of text (accents dropped), the rest as single underscores, cut
 * to max characters
 */
function cleanNamePart(text, max) {
    return String(text === undefined || text === null ? '' : text)
        .normalize('NFD').replace(/[\u0300-\u036f]/g, '')
        .replace(/[^A-Za-z0-9-]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .substring(0, max)
        .replace(/_+$/, '');
}

/**
 * <Reference ID>_<original name>_<title>_<record uuid>[_<file uuid>].<ext>  (the file uuid only
 * for a reference's second and later files)
 */
function referencePdfName(reference_id, original_name, title, record_uuid, extra) {
    let base = path.basename(String(original_name || 'reference.pdf'));
    let ext = path.extname(base);
    let stem = path.basename(base, ext);
    ext = ext.replace(/[^A-Za-z0-9.]/g, '').toLowerCase();
    if(ext === '' || ext === '.') ext = '.pdf';
    let parts = [
        reference_id === null ? '' : String(reference_id),
        cleanNamePart(stem, 120),
        cleanNamePart(title, reference_pdfs.title_length),
        record_uuid,
        extra || ''
    ];
    return parts.filter(Boolean).join('_') + ext;
}

/**
 * 00000-00999 for Reference IDs 0-999, and so on; "other" without one
 */
function referencePdfGroup(reference_id) {
    if(reference_id === null) return 'other';
    let start = Math.floor(reference_id / reference_pdfs.group_size) * reference_pdfs.group_size;
    return String(start).padStart(5, '0') + '-' + String(start + reference_pdfs.group_size - 1).padStart(5, '0');
}

/**
 * Makes link_path a hard link to file_path (a copy if the filesystem won't link)
 */
function linkStagedFile(file_path, link_path) {
    try {
        if(fs.statSync(link_path).ino === fs.statSync(file_path).ino) return;
    } catch(e) {}
    try { fs.unlinkSync(link_path); } catch(e) {}
    try {
        fs.linkSync(file_path, link_path);
    } catch(e) {
        fs.copyFileSync(file_path, link_path);
    }
}

function referenceField(fields, template_field_uuid) {
    for(let i = 0; i < fields.length; i++) {
        let field = fields[i][Object.keys(fields[i])[0]];
        if(field && field.template_field_uuid === template_field_uuid) return field;
    }
    return undefined;
}

/**
 * Stages one reference's PDF(s) (see reference_pdfs above), and deletes that reference's other
 * staged copies: an old name, an old group, or a public copy of a PDF that is no longer public.
 *
 * @param ref_record  the reference's record JSON (/api/v5/dataset/record/<uuid>)
 * @param base_url    the ODR base url (job's base_url), for API downloads
 */
async function processReferencePdf(ref_record, base_url) {
    if(!ref_record || typeof ref_record.record_uuid !== 'string'
        || !/^[0-9a-f]{20,40}$/.test(ref_record.record_uuid)
    ) {
        return;
    }
    let record_uuid = ref_record.record_uuid;
    let fields = ref_record['fields_' + ref_record.template_uuid]
        || ref_record['fields_' + ref_record.database_uuid] || [];

    let id_field = referenceField(fields, reference_pdfs.reference_id_field);
    let reference_id = id_field ? parseInt(id_field.value, 10) : NaN;
    if(isNaN(reference_id) || reference_id < 0) reference_id = null;
    let title_field = referenceField(fields, reference_pdfs.title_field);
    let title = title_field ? title_field.value : '';
    let file_field = referenceField(fields, reference_pdfs.file_field);
    let files = (file_field && Array.isArray(file_field.files)) ? file_field.files : [];

    let root = path.join(base_fs_path, 'reference_pdfs');
    let folder = path.join(root, 'all', referencePdfGroup(reference_id));
    let public_folder = path.join(root, 'public');
    let record_public = api.isPublicRecord(ref_record);
    let now = new Date();
    let keep = {};

    for(let j = 0; j < files.length; j++) {
        let file = files[j];
        let meta = file._file_metadata || {};
        let is_public = new Date(meta._public_date) <= now;
        let name = referencePdfName(reference_id, file.original_name, title, record_uuid,
            j > 0 ? file.file_uuid : '');
        let target = path.join(folder, name);

        if(!isFileUpToDate(target, meta._create_date)) {
            if(reference_pdfs.limit > 0 && countStagedFiles(path.join(root, 'all')) >= reference_pdfs.limit) {
                // Sample run: enough already
                continue;
            }
            fs.mkdirSync(folder, { recursive: true });
            try {
                if(is_public) {
                    console.log('Download reference PDF: ', file.href, ' (' + file.file_size + ' bytes)');
                    await downloadFile(file.href, target);
                }
                else {
                    // Not public: through the API, as the builder's user
                    let api_url = base_url + '/api/v5/file/' + file.file_uuid;
                    console.log('Download reference PDF (API): ', api_url, ' (' + file.file_size + ' bytes)');
                    await downloadFile(api_url, target, ['--header=Authorization: Bearer ' + token]);
                }
            }
            catch(e) {
                // An older copy, if there is one, stays until a download works
                console.log('Error downloading reference PDF: ', name, e.message || e);
            }
        }
        if(!fs.existsSync(target)) continue;
        keep[target] = true;

        if(is_public && record_public) {
            fs.mkdirSync(public_folder, { recursive: true });
            let public_copy = path.join(public_folder, name);
            linkStagedFile(target, public_copy);
            keep[public_copy] = true;
        }
    }

    // This reference's other copies
    let old_copies = fg.sync(
        ['all/*/*_' + record_uuid + '.*', 'all/*/*_' + record_uuid + '_*', 'public/*_' + record_uuid + '.*', 'public/*_' + record_uuid + '_*'],
        { cwd: root, absolute: true, onlyFiles: true, ignore: ['**/*.part'] }
    );
    for(let old_copy of old_copies) {
        if(!keep[path.resolve(old_copy)]) {
            console.log('Deleting reference PDF: ', old_copy);
            fs.unlinkSync(old_copy);
        }
    }
}

/**
 * Number of files already staged under a kind's folder, for HI_RES_SAMPLE_LIMIT
 */
function countStagedFiles(kind_dir) {
    if(!fs.existsSync(kind_dir)) return 0;
    return fg.sync(['**/*'], { cwd: kind_dir, onlyFiles: true, dot: false, ignore: ['**/*.part'] }).length;
}

/**
 * Copies a Hi-Res sample photos record's files into its folders (see hi_res above), downloading
 * only what's missing or older than the file, and deleting anything in that record's folders
 * that's no longer on the record.  One folder per RRUFF ID because these names don't carry the
 * file uuid the other exports use to find a record's old copies, and aren't unique on their own
 * (DSCN0001.JPG...).
 *
 * @param hr_record  the Hi-Res record, from the sample record's JSON
 * @param base_url   the ODR base url (job's base_url), for API downloads
 * @param record_public  whether the sample and this Hi-Res record are both public.  When not, the
 *                   public kind (JPEG) stages nothing and clears what it staged before; the
 *                   private kind (Photoshop) is staged as usual.
 */
async function processHiResPhotos(hr_record, base_url, record_public) {
    let fields = hr_record['fields_' + (hr_record.template_uuid || hr_record.database_uuid)];
    if(fields === undefined) return;

    // The RRUFF ID names the folder; fall back to the record uuid
    let rruff_id = '';
    for(let i = 0; i < fields.length; i++) {
        let field = fields[i][Object.keys(fields[i])[0]];
        if(field.field_uuid === hi_res.rruff_id_field && typeof field.value === 'string') {
            rruff_id = field.value.trim();
        }
    }
    let folder_name = rruff_id.replace(/[^A-Za-z0-9_.-]/g, '_').replace(/^\.+/, '');
    if(folder_name === '') folder_name = hr_record.record_uuid;
    if(!folder_name) return;
    // R060512 -> R0605; anything without an id goes in "other"
    let group = (rruff_id !== '' && folder_name.length >= 5) ? folder_name.substring(0, 5) : 'other';

    let now = new Date();
    for(let i = 0; i < fields.length; i++) {
        let field = fields[i][Object.keys(fields[i])[0]];
        let kind = hi_res.kinds[field.field_uuid];
        if(kind === undefined || !Array.isArray(field.files)) continue;

        let kind_dir = path.join(base_fs_path, kind.folder);
        let folder = kind.grouped ? path.join(kind_dir, group, folder_name) : path.join(kind_dir, folder_name);
        let staged = hi_res.sample_limit > 0 ? countStagedFiles(kind_dir) : 0;
        let valid_files = [];
        let used_names = {};

        for(let j = 0; j < field.files.length; j++) {
            let file = field.files[j];
            let meta = file._file_metadata || {};
            let is_public = new Date(meta._public_date) <= now;
            if(!kind.include_non_public && !(is_public && record_public)) continue;

            // The original name, without any path; made unique within this folder
            let name = path.basename(String(file.original_name || ('File_' + file.id)));
            if(used_names[name.toLowerCase()]) {
                let ext = path.extname(name);
                name = path.basename(name, ext) + '__' + file.file_uuid + ext;
            }
            used_names[name.toLowerCase()] = true;

            let target = path.join(folder, name);
            if(isFileUpToDate(target, meta._create_date)) {
                valid_files.push(target);
                continue;
            }

            if(hi_res.sample_limit > 0 && staged >= hi_res.sample_limit) {
                // Sample run: enough of this kind already.  Not valid, so a copy left over from
                //  before is cleared out below.
                continue;
            }

            valid_files.push(target);
            fs.mkdirSync(folder, { recursive: true });
            try {
                if(is_public) {
                    console.log('Download hi-res file: ', file.href, ' (' + file.file_size + ' bytes)');
                    await downloadFile(file.href, target);
                }
                else {
                    // Not public: through the API, as the builder's user (which may download
                    //  files over the API's usual 125 MB limit)
                    let api_url = base_url + '/api/v5/file/' + file.file_uuid;
                    console.log('Download hi-res file (API): ', api_url, ' (' + file.file_size + ' bytes)');
                    await downloadFile(api_url, target, ['--header=Authorization: Bearer ' + token]);
                }
                staged++;
            }
            catch(e) {
                console.log('Error downloading hi-res file: ', name, e.message || e);
            }
        }

        // Anything else in this record's folder is no longer on the record
        if(fs.existsSync(folder)) {
            for(let entry of fs.readdirSync(folder)) {
                let entry_path = path.join(folder, entry);
                if(valid_files.indexOf(entry_path) === -1 && fs.statSync(entry_path).isFile()) {
                    console.log('Deleting hi-res file: ', entry_path);
                    fs.unlinkSync(entry_path);
                }
            }
            if(fs.readdirSync(folder).length === 0) fs.rmdirSync(folder);
        }
    }
}

/**
 * Downloads url to filename, and only returns once it's done.  Written to a temporary name
 * first, so a failed or partial download never sits there looking current (wgetFile writes in
 * place and doesn't wait, which is fine for small files but not for 200 MB Photoshop files: a
 * build would start hundreds at once).
 *
 * @param {string[]} extra_args  more wget arguments (an Authorization header)
 */
function downloadFile(url, filename, extra_args) {
    // The job's base_url is scheme-relative ("//dev.rruff.net/odr_rruff"); wget needs a scheme
    if(url.indexOf('//') === 0) url = 'https:' + url;
    let tmp = filename + '.part';
    // -S: the server's response headers on stderr, for the status of a failure
    let args = ['-nv', '-S'].concat(extra_args || [], ['-O', tmp, url]);
    return new Promise(function(resolve, reject) {
        execFile('wget', args, { maxBuffer: 1024 * 1024 }, function(error, stdout, stderr) {
            if(error) {
                try { fs.unlinkSync(tmp); } catch(e) {}
                let statuses = String(stderr || '').match(/HTTP\/[0-9.]+ [0-9]{3}[^\r\n]*/g) || [];
                // not error.message: it holds the token
                reject(new Error('wget exit ' + error.code + (statuses.length ? ' (' + statuses[statuses.length - 1].trim() + ')' : '')));
                return;
            }
            fs.renameSync(tmp, filename);
            resolve();
        });
    });
}

async function processSampleImages(child_record) {
    for (let i = 0; i < child_record['fields_' + child_record.template_uuid].length; i++) {
        let child_field = child_record['fields_' + child_record.template_uuid][i];
        let key = Object.keys(child_field)[0];
        // console.log('Child Field: ', child_field[key].template_field_uuid);

        // Search stubs
        // let stubs = [];
        let directory_files = [];
        // Files that should be present
        let valid_files = [];
        if(child_field[key].template_field_uuid === template_uuids['sample_image']) {
            let files = child_field[key].files;
            let file_updated = child_field[key].files[0]._file_metadata._create_date;

            for(let j = 0; j < files.length; j++) {
                // Check quality
                // TODO Determine if we need to check public date
                if(
                    files[j]._file_metadata._quality > 0
                    && files[j].parent_image_id === undefined
                ) {
                    // This is a quality image
                    // console.log('QUALITY FILE: ', files[j].file_uuid);
                    let image_folder = base_fs_path + '/rruff_good_images';
                    if(files[j].original_name.match(files[j].file_uuid)) {
                        let image_stub = files[j].original_name.split(files[j].file_uuid)[0].replace(/([\(\)])/, '\\$1');
                        let image_files_search = image_folder + '/' + image_stub + '*';
                        // console.log('Search for images: ', image_folder + '/' + image_stub + '*');
                        // stubs.push(image_folder + '/' + image_stub);
                        const entries = fg.sync([image_files_search], { dot: false });
                        // console.log('Entries: ', entries);
                        directory_files.push(...entries)

                        // This is a valid file
                        let new_file = image_folder + '/' + files[j].original_name;
                        valid_files.push(new_file);

                        let found = false;
                        for(let k = 0; k < entries.length; k++) {
                            if(entries[k] === new_file) {
                                // Check if file exists and is up to date
                                found = isFileUpToDate(entries[k], file_updated);
                            }
                        }

                        if(!found) {
                            // Download and write file
                            const downloadPath = path.resolve(image_folder); // Ensure this directory exists or create it
                            if (fs.existsSync(downloadPath)){
                                console.log('Directory found: ', downloadPath);
                                try {
                                    console.log('Download file: ', files[j].href);
                                    // await downloadFile(files[j].href, image_folder);
                                    await wgetFile(files[j].href, new_file);
                                }
                                catch(e) {
                                    console.log('Error downloading file: ', e);
                                }
                            }
                            else {
                                console.log('Directory not found: ', downloadPath);
                            }
                        }
                    }
                }
            }

            // Delete images that aren't supposed to be there
            for(let j= 0; j < directory_files.length; j++) {
                // console.log('Validating file: ', directory_files[j]);
                if(valid_files.indexOf(directory_files[j]) === -1) {
                    // Delete this file
                    // console.log('Deleting file: ', directory_files[j]);
                    fs.unlinkSync(directory_files[j]);
                }
            }
        }
    }
}

// [DIR]	infrared/	2025-05-18 00:30	-
// Processed.zip	2025-05-18 00:30	13M
// RAW.zip

async function processFiles(record) {
    // console.log('\n\n\n\nPROCESS FILES: ', record.template_uuid);
    if(record !== undefined) {
        // console.log('\n\n\n\nFound Record UUID: ', record)
        // console.log('\n\nDone\n\n\n\n');
        let file_types = [
            'dif_file',
            'cell_data',
            'cell_output_data',
            'xy_raw',
            'xy_processed',
            'infrared_raw',
            'microprobe_data'
            // 'infrared_processed'
        ]

        let directory_files = [];
        // Files that should be present
        let valid_files = [];
        // Process all types
        for(let i = 0; i < file_types.length; i++) {
            let file_type = file_types[i];
            let file = undefined;
            let field = await findFieldByTemplateUUID(
                record['fields_' + record.template_uuid],
                template_uuids[file_type]
            );

            // Skip if field not found
            if(field === undefined) {
                // console.log('Field not found: ' + template_uuids[file_type] + ' ' + record.record_uuid);
                continue;
            }

            // console.log('File Field: [' + file_type + ']', field.files[0].original_name);
            // console.log('File Quality: [' + file_type + ']', field.files[0]._file_metadata._quality);
            file = field.files[0];

            if(file !== undefined) {
                let file_uuid = field.files[0].file_uuid;
                // console.log('File UUID: ', file_uuid);
                let file_name = field.files[0].original_name;
                // console.log('File Name: ', file_name);
                let file_url = field.files[0].href;
                // console.log('File URL: ', file_url);
                let file_quality = field.files[0]._file_metadata._quality;
                // console.log('File Quality: ', file_quality);
                let file_updated = field.files[0]._file_metadata._create_date;

                // Determine Directory Name
                let output_file_directory = '';
                switch (file_type) {
                    case 'dif_file':
                        output_file_directory = 'powder/dif';
                        break;
                    case 'cell_data':
                        output_file_directory = 'powder/refinement_data';
                        break;
                    case 'cell_output_data':
                        output_file_directory = 'powder/refinement_output_data';
                        break;
                    case 'xy_processed':
                        output_file_directory = 'powder/xy_processed';
                        break;
                    case 'xy_raw':
                        output_file_directory = 'powder/xy_raw';
                        break;
                    case 'infrared_processed':
                        output_file_directory = 'infrared/processed';
                        break;
                    case 'infrared_raw':
                        output_file_directory = 'infrared/raw';
                        break;
                    case 'microprobe_data':
                        if(file_name.match(/pdf$/)) {
                            output_file_directory = 'chemistry/reference_pdf';
                        }
                        else {
                            output_file_directory = 'chemistry/microprobe_data';
                        }
                        break;
                }

                let folder = base_fs_path + '/' + output_file_directory;
                if(file_name.match(file_uuid)) {
                    let stub = file_name.split(file_uuid)[0].replace(/([\(\)])/, '\\$1');
                    let files_search = folder + '/' + stub + '*';
                    console.log('Search for files: ', folder + '/' + stub + '*');
                    // stubs.push(folder + '/' + stub);
                    const entries = fg.sync([files_search], { dot: false });
                    console.log('Entries: ', entries);
                    directory_files.push(...entries)

                    // This is a valid file
                    let new_file = folder + '/' + file_name;
                    valid_files.push(new_file);

                    let found = false;
                    for(let k = 0; k < entries.length; k++) {
                        if(entries[k] === new_file) {
                            // Check if file exists and is up to date
                            found = isFileUpToDate(entries[k], file_updated);
                        }
                    }


                    if(!found) {
                        // Download and write file
                        const downloadPath = path.resolve(folder); // Ensure this directory exists or create it
                        if (fs.existsSync(downloadPath)){
                            console.log('Directory found: ', downloadPath);
                            try {
                                console.log('Download file: ', file_url);
                                await wgetFile(file_url, new_file);
                            }
                            catch(e) {
                                console.log('Error downloading file: ', e);
                            }
                        }
                        else {
                            console.log('Directory not found: ', downloadPath);
                        }
                    }
                }
            }
        }

        for(let i= 0; i < directory_files.length; i++) {
            console.log('Validating file: ', directory_files[i]);
            if(valid_files.indexOf(directory_files[i]) === -1) {
                // Delete this file
                console.log('Deleting file: ', directory_files[i]);
                fs.unlinkSync(directory_files[i]);
            }
        }
    }
}


async function processRamanFiles(file_record) {
    if(file_record === undefined) {
        // console.log('File Record is undefined');
        return
    }
    // Search stubs
    let directory_files = [];
    // Files that should be present
    let valid_files = [];

    console.log('Child Record Match: ', file_record.template_uuid);
    if (
        file_record.template_uuid === template_uuids['raman_file_record']
        || file_record.template_uuid === template_uuids['raman_broad_scan_file_record']
    ) {
        console.log('File Record Match: ', file_record.template_uuid);
        // This is a RAMAN Record
        for (let k = 0; k < file_record['fields_' + file_record.template_uuid].length; k++) {
            let child_field = file_record['fields_' + file_record.template_uuid][k];
            let key = Object.keys(child_field)[0];
            // console.log('Child Field: ', child_field[key].template_field_uuid);

            /*
                Quality
                -1 - ignore
                0 - unrated
                1 - poor
                2 - fair
                3 - excellent
             */

            let file = undefined;
            let file_type = '';
            if (child_field[key].template_field_uuid === template_uuids['raw_raman_file']) {
                // RAW File Field
                console.log('RAW File Field: ', child_field[key].files[0].original_name);
                console.log('RAW File Quality: ', child_field[key].files[0]._file_metadata._quality);
                file = child_field[key].files[0];
            } else if (child_field[key].template_field_uuid === template_uuids['processed_raman_file']) {
                // Processed File Field
                console.log('Processed File Field: ', child_field[key].files[0].original_name);
                console.log('Processed File Quality: ', child_field[key].files[0]._file_metadata._quality);
                file = child_field[key].files[0];
            } else if (child_field[key].template_field_uuid === template_uuids['processed_broad_scan_raman_file']) {
                // Processed File Field
                console.log('Processed BROAD SCAN File Field: ', child_field[key].files[0].original_name);
                console.log('Processed BROAD SCAN File Quality: ', child_field[key].files[0]._file_metadata._quality);
                file = child_field[key].files[0];
                file_type = 'broad_scan';
            } else if (child_field[key].template_field_uuid === template_uuids['raw_broad_scan_raman_file']) {
                // Raw File Field
                console.log('Raw BROAD SCAN File Field: ', child_field[key].files[0].original_name);
                console.log('Raw BROAD SCAN File Quality: ', child_field[key].files[0]._file_metadata._quality);
                file = child_field[key].files[0];
                file_type = 'broad_scan';
            }

            if (file !== undefined) {
                let file_uuid = child_field[key].files[0].file_uuid;
                console.log('File UUID: ', file_uuid);
                let file_name = child_field[key].files[0].original_name;
                console.log('File Name: ', file_name);
                let file_url = child_field[key].files[0].href;
                console.log('File URL: ', file_url);
                let file_quality = child_field[key].files[0]._file_metadata._quality;
                console.log('File Quality: ', file_quality);
                let file_updated = child_field[key].files[0]._file_metadata._create_date;


                // Determine Directory Name
                let output_file_directory = '';
                if (file_type === 'broad_scan') {
                    // console.log('File Name: ', file_name);
                    // console.log('Broad Scan File');
                    output_file_directory = 'lr-raman';
                } else {
                    switch (file_quality) {
                        case '-1':
                            // Ignore
                            output_file_directory = 'ignore';
                            break;
                        case '0':
                            // Unrated
                            output_file_directory = 'unrated';
                            break;
                        case '1':
                            // Poor
                            output_file_directory = 'poor';
                            break;
                        case '2':
                            // Fair
                            output_file_directory = 'fair';
                            break;
                        case '3':
                            // Excellent
                            output_file_directory = 'excellent';
                            break;
                    }

                    if (file_name.match(/______Raman/)) {
                        output_file_directory += '_unoriented';
                    } else if (file_name.match(/unoriented/)) {
                        // Unoriented
                        output_file_directory += '_unoriented';
                    } else {
                        // Oriented
                        output_file_directory += '_oriented';
                    }
                }

                /*
                    [DIR]	raman/	2025-05-18 03:32	-
                        LR-Raman.zip	2025-05-18 03:32	219M
                        excellent_oriented.zip	2025-05-18 02:34	75M
                        excellent_unoriented..>	2025-05-18 02:33	221M
                        fair_oriented.zip	2025-05-18 02:34	617K
                        fair_unoriented.zip	2025-05-18 02:34	57M
                        ignore_unoriented.zip	2025-05-18 02:35	1.5M
                        poor_oriented.zip	2025-05-18 02:35	20K
                        poor_unoriented.zip	2025-05-18 02:35	33M
                        unrated_oriented.zip	2025-05-18 02:35	39M
                        unrated_unoriented.zip
                 */

                let image_folder = base_fs_path + '/raman/' + output_file_directory;
                if (file_name.match(file_uuid)) {
                    let image_stub = file_name.split(file_uuid)[0].replace(/([\(\)])/, '\\$1');
                    let image_files_search = image_folder + '/' + image_stub + '*';
                    // console.log('Search for images: ', image_folder + '/' + image_stub + '*');
                    // stubs.push(image_folder + '/' + image_stub);
                    const entries = fg.sync([image_files_search], {dot: false});
                    // console.log('Entries: ', entries);
                    directory_files.push(...entries)

                    // This is a valid file
                    let new_file = image_folder + '/' + file_name;
                    valid_files.push(new_file);

                    let found = false;
                    for (let k = 0; k < entries.length; k++) {
                        if (entries[k] === new_file) {
                            // Check if file exists and is up to date
                            found = isFileUpToDate(entries[k], file_updated);
                        }
                    }

                    if (!found) {
                        // Download and write file
                        const downloadPath = path.resolve(image_folder); // Ensure this directory exists or create it
                        if (fs.existsSync(downloadPath)) {
                            console.log('Directory found: ', downloadPath);
                            try {
                                console.log('Download file: ', file_url);
                                await wgetFile(file_url, new_file);
                            } catch (e) {
                                console.log('Error downloading file: ', e);
                            }
                        } else {
                            console.log('Directory not found: ', downloadPath);
                        }
                    }
                }
            }
        }
    }

    // console.log('Valid Files: ', valid_files);
    // Delete images that aren't supposed to be there
    // TODO - need to search all directories for stubs and delete not-valid
    // TODO - this won't work - need to find deleted files with separate query
    for (let i = 0; i < directory_files.length; i++) {
        // console.log('Validating file: ', directory_files[i]);
        if (valid_files.indexOf(directory_files[i]) === -1) {
            // Delete this file
            // console.log('Deleting file: ', directory_files[i]);
            fs.unlinkSync(directory_files[i]);
        }
    }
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

async function loadPage(page_url) {
    return await apiCall(page_url, '', 'GET');
}

// Shared client (api_client.js) -- retries dropped connections where that is safe
async function apiCall(api_url, post_data, method) {
    return api.apiCall(api_url, post_data, method, { token: token });
}

async function wgetFile(url, filename) {
    let cmd = 'wget -O "' + filename + '" ' + url;
    let child = await exec(
        cmd,
        async function (error, stdout, stderr) {
            console.log('stdout: ' + stdout);
            console.log('stderr: ' + stderr);
            if (error !== null) {
                console.log('exec error: ' + error);
                // wget -O creates (or truncates) the file before it knows the download failed. A
                //  refused download (a non-public file: 403/404) would leave an empty file under the
                //  file's real name, and the finisher would put it in a public zip. Remove it.
                fs.unlink(filename, function () {});
            }
        }
    );
}


async function findFieldByTemplateUUID (fields, target_uuid){
    if(fields === undefined) return undefined;
    for(let i = 0; i < fields.length; i++) {
        let child_field = fields[i]

        let key = Object.keys(child_field)[0];
        // console.log('Child Field: ', child_field[key].template_field_uuid);

        if (child_field[key].template_field_uuid === target_uuid) {
            return child_field[key];
        }
    }
}

async function findRecordByTemplateUUID (records, target_uuid){
    // console.log('Find Record By Template UUID: ', target_uuid);
    if(records === undefined) {
        // console.log('Records undefined');
        return undefined;
    }
    for(let i = 0; i < records.length; i++) {
        // console.log('Record Finder UUID: ' + records[i].template_uuid + ' ' + target_uuid)
        if(records[i].template_uuid === target_uuid) {
            // console.log('Found UUID: ', records[i].template_uuid)
            return records[i];
        }
        else if(records[i]['records_' + records[i].template_uuid] !== undefined) {
            let record = await findRecordByTemplateUUID(records[i]['records_' + records[i].template_uuid], target_uuid);
            if(record !== undefined) {
                return record;
            }
        }
    }
    return undefined
}


app();
