<?php

/**
 * Open Data Repository Data Publisher
 * ODR Graph Plugin
 * (C) 2015 by Nathan Stone (nate.stone@opendatarepository.org)
 * (C) 2015 by Alex Pires (ajpires@email.arizona.edu)
 * Released under the GPLv2
 *
 * This abstract class contains the code so Puppeteer can properly pre-render graphs, among other
 * assorted things that most graph plugins should have.
 */

namespace ODR\OpenRepository\GraphBundle\Plugins;


// Symfony
use Psr\Log\LoggerInterface;
// Other
use Pheanstalk\Pheanstalk;

abstract class ODRGraphPlugin
{
    /**
     * ODRGraph Plugin constructor.
     *
     * @param \Twig\Environment $templating
     * @param Pheanstalk $pheanstalk
     * @param string $site_baseurl
     * @param string $odr_web_directory
     * @param string $odr_files_directory
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly \Twig\Environment $templating,
        private readonly Pheanstalk $pheanstalk,
        private readonly string $site_baseurl,
        private readonly string $odr_web_directory,
        private readonly string $odr_files_directory,
        private readonly LoggerInterface $logger
    ) {

    }


    /**
     * Gets Puppeteer to build a static graph, and moves the resulting SVG into the proper directory.
     *
     * @param array $page_data An array of data about the graph to be created
     * @param string $graph_filepath The absolute path where the finalized svg file should be saved
     * @param string $builder_filepath A partial filepath to the html file read by puppeteer
     * @param array $files_to_delete The list of non-public files puppeteer needs to delete off the
     *                               server when it's done building the graph
     *
     * @throws \Exception
     */
    protected function buildGraph($page_data, $graph_filepath, $builder_filepath, $files_to_delete)
    {
        // Going to use Symfony to write files...
        $fs = new \Symfony\Component\Filesystem\Filesystem();

        // The HTML file that generates the svg graph needs to be created so puppeteer can use it
        $builder_html = $this->templating->render(
            $page_data['template_name'], $page_data
        );
        $fs->dumpFile($this->odr_web_directory.$builder_filepath, $builder_html);
        // The html file that puppeteer accesses over https can technically have ids of non-public
        //  files in it...but since the name of that html file is a combination of the file id hash
        //  and a random number, the chances of somebody actually guessing it in the time it takes
        //  for puppeteer to render/delete the html file is (hopefully) vanishingly low

        // The rendered svg is stored in the web-accessible space regardless of whether it has
        //  non-public data...but you would still need to guess the ids of the non-public files in
        //  the graph image to be able to access it

        // Create the JSON data to be passed to the puppeteer server...
        $json_data = [
            'site_baseurl' => $this->site_baseurl,
            'odr_web_dir' => $this->odr_web_directory,
//            'odr_files_dir' => $this->odr_files_directory,

            // This one doesn't have a full filepath, because puppeteer needs to load it via https
            'builder_filepath' => $builder_filepath,
            // These two already use absolute paths
            'graph_filepath' => $graph_filepath,
            'files_to_delete' => $files_to_delete,

            'selector' => $page_data['odr_chart_id'],
        ];
        $payload = json_encode($json_data);

        // ...and send it off
        $this->pheanstalk->useTube('create_graph_preview')->put($payload, 1, 0); // , $priority, $delay);
    }


    /**
     * Locates and deletes all static graphs for the given datatype that have been built from the
     * given datafield.
     *
     * @param int $datatype_id
     * @param int $datafield_id
     */
    protected function deleteCachedGraphs($datatype_id, $datafield_id)
    {
        // All the graph files have the primary datafield id immediately before the extension
        $filename_fragment = '_'.$datafield_id.'.svg';

        // Graphs are organized into subdirectories by datatype id
        $graph_filepath = $this->odr_web_directory.'/uploads/files/graphs/datatype_'.$datatype_id;
        if ( file_exists($graph_filepath) ) {
            $files = scandir($graph_filepath);
            foreach ($files as $filename) {
                // TODO - assumes linux?
                if ($filename === '.' || $filename === '..')
                    continue;

                // If this cached graph relied on the given datafield, then delete the image to
                //  force a rebuild later on
                if ( str_contains($filename, $filename_fragment) ) {
                    unlink($graph_filepath.'/'.$filename);
//                    $this->logger->debug('deleting "'.$graph_filepath.'/'.$filename.'"');
                }
            }
        }
    }
}
