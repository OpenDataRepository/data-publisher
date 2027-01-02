<?php

namespace ODR\AdminBundle\Tests\Controller;

use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use ODR\AdminBundle\Component\Utility\CurlUtility;
use PHPUnit\Framework\Attributes\Group;

#[Group('legacy')]
class APIControllerPublishTest extends WebTestCase
{
    public static $client = "";

    public static $token = "";
    public static $headers = [];

    // public static $base_url = "https://ahed-dev.nasawestprime.com/ahed-api/api/v3";
    // public static $base_url = "http://office_dev/app_dev.php/api/v3";
    // public static $base_url = "http://localhost:8000/app_dev.php/api/v3";
    public static $base_url = "";
    public static $username = "";
    public static $password = "";
    // Emails of existing ODR users the publish calls act as; they own the datasets
    // published in: 1 = testPublish1, 2 = testPublish2, 3 = testPublish3-5
    // (ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_1, _2, _3)
    public static $user_email_1 = "";
    public static $user_email_2 = "";
    public static $user_email_3 = "";

    public static $template_uuid = "2ea627b";

    public static $created_dataset = [];
    public static $created_datarecord = [];

    public static $template_data = [];

    /**
     * These tests talk to a live legacy API with a real login, so the login
     * comes from the environment (see ~/.config/odr-tests/odr-tests.ini).
     * When anything is missing, the whole class is skipped.
     */
    public static function setUpBeforeClass(): void
    {
        $base_url = getenv('ODR_TEST_LEGACY_API_BASEURL');
        $username = getenv('ODR_TEST_LEGACY_API_USERNAME');
        $password = getenv('ODR_TEST_LEGACY_API_PASSWORD');
        $emails = [1 => getenv('ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_1'), 2 => getenv('ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_2'), 3 => getenv('ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_3')];

        if ($base_url === false || $base_url === '' || $username === false || $username === '' || $password === false || $password === '' || in_array(false, $emails, true) || in_array('', $emails, true))
            self::markTestSkipped('Legacy API tests need ODR_TEST_LEGACY_API_BASEURL, ODR_TEST_LEGACY_API_USERNAME and ODR_TEST_LEGACY_API_PASSWORD and ODR_TEST_LEGACY_PUBLISH_USER_EMAIL_1, _2 and _3 to be set; skipping.');

        self::$base_url = rtrim($base_url, '/');
        self::$username = $username;
        self::$password = $password;
        self::$user_email_1 = $emails[1];
        self::$user_email_2 = $emails[2];
        self::$user_email_3 = $emails[3];
    }
    // public static $public_date = new \DateTime();
    public static $public_date = '2010-01-01 01:02:03';
    // public static $public_date = '2179-01-01 01:01:01';

    /**
     *
     * Retrieve a token for data access
     *
     */
    public function testToken()
    {

        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);
        // $timer = (getenv("TIMER") == "1" ? true : false);

        $post_data = json_encode([
            'username' => self::$username,
            'password' => self::$password
        ]);

        $cp = new CurlUtility(
            self::$base_url . '/token',
            ['Content-type: application/json'],
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        $content = $response['response'];

        // Show the actual content if debug enabled.
        ($debug ? fwrite(STDERR, 'Token Data:' . $content) : '');

        $token = json_decode((string) $content, true);

        if (!is_array($token)) {
            ($debug ? fwrite(STDERR, (string) $token) . "\n" : '');
        }

        // Token value should be set
        $this->assertTrue(isset($token['token']));

        self::$token = $token['token'];
        self::$headers = [
            'HTTP_AUTHORIZATION' => "Bearer {$token['token']}",
        ];

        ($debug ? fwrite(STDERR, print_r(self::$headers, true) . "\n") : '');
    }

    public function testPublish1()
    {
        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);

        $headers[] = 'Authorization: Bearer ' . self::$token;

        $post_data = [
            'user_email' => self::$user_email_1,
            'dataset_uuid' => 'cedd8b4dfafc2ae1791e379b1a7f',
            'public_date' => self::$public_date
        ];

        $cp = new CurlUtility(
            self::$base_url . '/dataset/publish',
            $headers,
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        ($debug ? fwrite(STDERR, 'Publish response: ' . print_r($response, true) . "\n") : '');

        $updated_dataset = json_decode((string) $response['response'], true);
        self::$created_dataset['dataset'] = $updated_dataset;

        ($debug ? fwrite(STDERR, 'Dataset: ' . print_r($updated_dataset, true) . "\n") : '');

        // Should have the user_email at least
        $this->assertTrue(isset($updated_dataset['database_uuid']));
    }

    public function testPublish2()
    {
        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);

        $headers[] = 'Authorization: Bearer ' . self::$token;

        $post_data = [
            'user_email' => self::$user_email_2,
            'dataset_uuid' => '72099f5',
            'public_date' => self::$public_date
        ];

        $cp = new CurlUtility(
            self::$base_url . '/dataset/publish',
            $headers,
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        ($debug ? fwrite(STDERR, 'Publish response: ' . print_r($response, true) . "\n") : '');

        $updated_dataset = json_decode((string) $response['response'], true);
        self::$created_dataset['dataset'] = $updated_dataset;

        ($debug ? fwrite(STDERR, 'Dataset: ' . print_r($updated_dataset, true) . "\n") : '');

        // Should have the user_email at least
        $this->assertTrue(isset($updated_dataset['database_uuid']));
    }

    public function testPublish3()
    {
        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);

        $headers[] = 'Authorization: Bearer ' . self::$token;

        $post_data = [
            'user_email' => self::$user_email_3,
            'dataset_uuid' => '78afeb8687f2df684c4d96f16593',
            'public_date' => self::$public_date
        ];

        $cp = new CurlUtility(
            self::$base_url . '/dataset/publish',
            $headers,
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        ($debug ? fwrite(STDERR, 'Publish response: ' . print_r($response, true) . "\n") : '');

        $updated_dataset = json_decode((string) $response['response'], true);
        self::$created_dataset['dataset'] = $updated_dataset;

        ($debug ? fwrite(STDERR, 'Dataset: ' . print_r($updated_dataset, true) . "\n") : '');

        // Should have the user_email at least
        $this->assertTrue(isset($updated_dataset['database_uuid']));
    }

    public function testPublish4()
    {
        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);

        $headers[] = 'Authorization: Bearer ' . self::$token;

        $post_data = [
            'user_email' => self::$user_email_3,
            'dataset_uuid' => '0fa9713',
            'public_date' => self::$public_date
        ];

        $cp = new CurlUtility(
            self::$base_url . '/dataset/publish',
            $headers,
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        ($debug ? fwrite(STDERR, 'Publish response: ' . print_r($response, true) . "\n") : '');

        $updated_dataset = json_decode((string) $response['response'], true);
        self::$created_dataset['dataset'] = $updated_dataset;

        ($debug ? fwrite(STDERR, 'Dataset: ' . print_r($updated_dataset, true) . "\n") : '');

        // Should have the user_email at least
        $this->assertTrue(isset($updated_dataset['database_uuid']));
    }

    public function testPublish5()
    {
        $debug = ((getenv("DEBUG") == "APIController" || getenv("DEBUG") == __FUNCTION__) ? true : false);

        $headers[] = 'Authorization: Bearer ' . self::$token;

        $post_data = [
            'user_email' => self::$user_email_3,
            'dataset_uuid' => 'a62bba8',
            'public_date' => self::$public_date
        ];

        $cp = new CurlUtility(
            self::$base_url . '/dataset/publish',
            $headers,
            false,
            true,
            __FUNCTION__
        );

        $response = $cp->post($post_data);
        ($debug ? fwrite(STDERR, 'Publish response: ' . print_r($response, true) . "\n") : '');

        $updated_dataset = json_decode((string) $response['response'], true);
        self::$created_dataset['dataset'] = $updated_dataset;

        ($debug ? fwrite(STDERR, 'Dataset: ' . print_r($updated_dataset, true) . "\n") : '');

        // Should have the user_email at least
        $this->assertTrue(isset($updated_dataset['database_uuid']));
    }

}

