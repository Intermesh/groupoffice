<?php

namespace go\modules\community\documentserver\service;

use Firebase\JWT\JWT;
use go\core\http\Client;
use go\modules\community\documentserver\model\Settings;

class DocumentService
{
	/**
	 * @param string $expected_key
	 * @return string
	 */
    public static function GenerateRevisionId(string $expected_key): string
    {
        if (strlen($expected_key) > 20) {
            $expected_key = crc32($expected_key);
        }
        $key = preg_replace("[^0-9-.a-zA-Z_=]", "_", $expected_key);
        $key = substr($key, 0, min(array(strlen($key), 20)));
        return $key;
    }

	/**
	 * The method is to convert the file to the required format
	 *
	 * Example:
	 * string convertedDocumentUri;
	 * GetConvertedUri("http://helpcenter.onlyoffice.com/content/GettingStarted.pdf", ".pdf", ".docx", "http://helpcenter.onlyoffice.com/content/GettingStarted.pdf", false, out convertedDocumentUri);
	 *
	 * @param string $document_uri Uri for the document to convert
	 * @param string $from_extension Document extension
	 * @param string $to_extension Extension to which to convert
	 * @param string $document_revision_id Key for caching on service
	 * @param bool $is_async Perform conversions asynchronously
	 * @param string $converted_document_uri Uri to the converted document
	 *
	 * @return int
	 * @throws \Exception
	 */
    function GetConvertedUri($document_uri, $from_extension, $to_extension, $document_revision_id, $is_async, &$converted_document_uri, array $options = [])
    {
        $converted_document_uri = "";
        $responseFromConvertService = $this->SendRequestToConvertService($document_uri, $from_extension, $to_extension, $document_revision_id, $is_async, $options);
        $json = json_decode($responseFromConvertService, true);
//go()->debug($json);
        $errorElement = isset($json["error"]) ? $json["error"] : null;
        if ($errorElement !== NULL && $errorElement !== "") {
            $this->ProcessConvServResponseError($errorElement);
        }

        $isEndConvert = $json["endConvert"];
        $percent = $json["percent"];

        if ($isEndConvert !== NULL && $isEndConvert === true) {
            $converted_document_uri = $json["fileUrl"];
            $percent = 100;
        } else if ($percent >= 100)
            $percent = 99;

        return $percent;
    }

	/**
	 * Request for conversion to a service
	 *
	 * @param string $document_uri Uri for the document to convert
	 * @param string $from_extension Document extension
	 * @param string $to_extension Extension to which to convert
	 * @param string $document_revision_id Key for caching on service
	 * @param bool $is_async Perform conversions asynchronously
	 * @param array $options Other parameters of the conversion, like "thumbnail"
	 *
	 * @return string Document request result of conversion
	 * @throws \Exception
	 */
    function SendRequestToConvertService(string $document_uri, string $from_extension, string $to_extension, string $document_revision_id, bool $is_async, array $options = []): string
    {
        $documentServerUrl = Settings::get()->documentServerUrl;
        if (empty($documentServerUrl)) {
            throw new \Exception('GroupOffice Docs is not configured. Please contact your administrator.');
        }

        $urlToConverter = rtrim($documentServerUrl, '/') . "/ConvertService.ashx";

        if (empty($document_revision_id)) {
            $document_revision_id = $document_uri;
        }

        $document_revision_id = self::GenerateRevisionId($document_revision_id);

        if (empty($from_extension)) {
            $from_extension = pathinfo($document_uri)["extension"];
        } else {
            $from_extension = trim($from_extension, ".");
        }

        $data = [
            "async" => $is_async,
            "url" => $document_uri,
            "outputtype" => trim($to_extension, '.'),
            "filetype" => trim($from_extension, '.'),
            "title" => $document_revision_id . "." . $from_extension,
            "key" => $document_revision_id
        ] + $options;

        $curlOptions = [];

        $headers = [
            "Content-type: application/json; charset=utf-8",
            "Accept: application/json",
        ];

        if (!empty(Settings::get()->documentServerSecret)) {
            $params = [
                "payload" => $data
            ];

	          $headerName = Settings::get()->authorizationHeader;

            $token = JWT::encode($params, Settings::get()->jwtSecret(), 'HS256');
            $headers[] = $headerName . ": Bearer " . $token;

            $data["token"] = JWT::encode($data, Settings::get()->jwtSecret(), 'HS256');
        }

        $curlOptions[CURLOPT_HTTPHEADER] = $headers;

        return $this->Request($urlToConverter, json_encode($data), 'POST', $curlOptions);
    }

	/**
	 * Generate an error code table of convertion
	 *
	 * @param int $errorCode - Error code
	 *
	 * @return void
	 * @throws \Exception
	 */
    function ProcessConvServResponseError(int $errorCode): void
    {
        $errorMessageTemplate = "Error occurred in the document service";
        $errorMessage = "";

        switch ($errorCode) {
            case -20:
                $errorMessage = $errorMessageTemplate . ": Error encrypt signature";
                break;
            case -8:
                $errorMessage = $errorMessageTemplate . ": Invalid token";
                break;
            case -7:
                $errorMessage = $errorMessageTemplate . ": Error document request";
                break;
            case -6:
                $errorMessage = $errorMessageTemplate . ": Error while accessing the conversion result database";
                break;
            case -5:
                $errorMessage = $errorMessageTemplate . ": Incorrect password";
                break;
            case -4:
                $errorMessage = $errorMessageTemplate . ": Error while downloading the document file to be converted.";
                break;
            case -3:
                $errorMessage = $errorMessageTemplate . ": Conversion error";
                break;
            case -2:
                $errorMessage = $errorMessageTemplate . ": Timeout conversion error";
                break;
            case -1:
                $errorMessage = $errorMessageTemplate . ": Unknown error";
                break;
            case 0:
                break;
            default:
                $errorMessage = $errorMessageTemplate . ": ErrorCode = " . $errorCode;
                break;
        }

        throw new \Exception($errorMessage);
    }

	/**
	 * Error codes of the command service
	 */
	public const COMMAND_ERRORS = [
		1 => 'Document key is missing or no document with the key could be found',
		2 => 'Callback URL is not correct',
		3 => 'Internal server error',
		4 => 'No changes were applied to the document before the forcesave command was received',
		5 => 'Command not correct',
		6 => 'Invalid token'
	];

	/**
	 * Send a command to the command service of the document server
	 *
	 * Commands are "drop", "forcesave", "info", "license", "meta" and "version". See
	 * https://api.onlyoffice.com/docs/docs-api/additional-api/command-service/
	 *
	 * @param string $command The command, sent as "c"
	 * @param array $params The other parameters, like "key" and "users"
	 * @return array The response. "error" is 0 when the command succeeded, see {@see COMMAND_ERRORS} for the others.
	 * @throws \Exception When the document server isn't configured, can't be reached or answers with invalid JSON
	 */
	public function command(string $command, array $params = []): array
	{
		$documentServerUrl = Settings::get()->documentServerUrl;
		if (empty($documentServerUrl)) {
			throw new \Exception('GroupOffice Docs is not configured. Please contact your administrator.');
		}

		$data = ['c' => $command] + $params;

		$headers = [
			"Content-type: application/json; charset=utf-8",
			"Accept: application/json",
		];

		if (!empty(Settings::get()->documentServerSecret)) {
			$secret = Settings::get()->jwtSecret();
			$headers[] = Settings::get()->authorizationHeader . ": Bearer " . JWT::encode(['payload' => $data], $secret, 'HS256');
			$data['token'] = JWT::encode($data, $secret, 'HS256');
		}

		$body = $this->Request(rtrim($documentServerUrl, '/') . '/command', json_encode($data), 'POST', [CURLOPT_HTTPHEADER => $headers]);

		$response = json_decode($body, true);
		if (!is_array($response) || !isset($response['error'])) {
			throw new \Exception('The document server sent an invalid answer to the command "' . $command . '"');
		}

		return $response;
	}

	/**
	 * Run a script with the Document Builder of the document server, and wait for it
	 *
	 * The script carries its own data: the document server passes an "argument" on a command line, which allows only
	 * about 128 KB, and a token in the header with it would exceed the header size of the web server.
	 *
	 * @param string $scriptUrl The URL the document server downloads the script from
	 * @return array<string, string> The files the script saved: name => URL on the document server
	 * @throws \Exception When the document server can't be reached or the script fails
	 */
	public function build(string $scriptUrl): array
	{
		$documentServerUrl = Settings::get()->documentServerUrl;
		if (empty($documentServerUrl)) {
			throw new \Exception('GroupOffice Docs is not configured. Please contact your administrator.');
		}

		$data = ['async' => false, 'url' => $scriptUrl];
		$headers = ["Content-type: application/json; charset=utf-8", "Accept: application/json"];
		if (!empty(Settings::get()->documentServerSecret)) {
			$secret = Settings::get()->jwtSecret();
			$headers[] = Settings::get()->authorizationHeader . ": Bearer " . JWT::encode(['payload' => $data], $secret, 'HS256');
			$data['token'] = JWT::encode($data, $secret, 'HS256');
		}

		$body = $this->Request(rtrim($documentServerUrl, '/') . '/docbuilder', json_encode($data), 'POST', [CURLOPT_HTTPHEADER => $headers]);

		$response = json_decode($body, true);
		if (!is_array($response)) {
			throw new \Exception('The document server sent an invalid answer to the Document Builder request');
		}
		if (!empty($response['error'])) {
			throw new \Exception('The Document Builder failed with error ' . (int) $response['error']);
		}
		if (empty($response['end']) || !isset($response['urls']) || !is_array($response['urls'])) {
			throw new \Exception('The Document Builder didn\'t finish');
		}

		return array_filter($response['urls'], fn($url, $name) => is_string($name) && is_string($url), ARRAY_FILTER_USE_BOTH);
	}

	/**
	 * Download a file of the document server to a temporary file
	 *
	 * Only from the document server that is configured in GroupOffice: the scheme, host and port must be the same.
	 * Comparing the start of the URL would also allow "https://docserver.example.com.evil.tld". Redirects are not
	 * followed, because they could lead to another server.
	 *
	 * @throws \InvalidArgumentException When the URL is of another server
	 * @throws \Exception When the download fails
	 */
	public static function download(string $url, \go\core\fs\File $file): void
	{
		self::validateUrl($url);

		$httpClient = new Client();
		$httpClient->setOption(CURLOPT_FOLLOWLOCATION, false);
		$response = $httpClient->download($url, $file);
		if ($response['status'] < 200 || $response['status'] >= 300) {
			$file->delete();
			throw new \go\core\http\Exception(502, "The document server answered with HTTP status " . $response['status']);
		}
	}

	/**
	 * Check that a URL is of the document server that is configured in GroupOffice
	 *
	 * @throws \InvalidArgumentException
	 */
	public static function validateUrl(string $url): void
	{
		if (!\go\core\util\Url::isSameOrigin($url, Settings::get()->documentServerUrl)) {
			throw new \InvalidArgumentException("The document server sent a different URL than configured in GroupOffice, which is not allowed. URL provided by the document server: " . $url);
		}
	}

	/**
	 * Request health status
	 *
	 * @return bool
	 * @throws \Exception
	 */
    public function HealthCheckRequest(): bool
    {
        $documentServerUrl = Settings::get()->documentServerUrl;

        if (empty($documentServerUrl)) {
            throw new \Exception("GroupOffice Docs is not configured. Please contact your administrator.");
        }

        $urlHealthCheck = rtrim($documentServerUrl, '/') . "/healthcheck";

        $response = $this->Request($urlHealthCheck);

        return $response === "true";
    }

    /**
     * Request to Document Server with turn off verification
     *
     * @param string $url - request address
     * @param null $data - request data
     * @param string $method - request method
     * @param array $opts - request options
     *
     * @return string
     * @throws \Exception
     */
    public function Request(string $url, $data = null, string $method = "GET", array $opts = []): string
    {
        $httpClient = new Client();

        foreach ($opts as $option => $value) {
            $httpClient->setOption($option, $value);
        }

        $httpClient->setOption(CURLOPT_SSL_VERIFYPEER, false);
        $httpClient->setOption(CURLOPT_TIMEOUT, Settings::get()->documentServerTimeout);

        if (strtolower($method) === "post") {
            $response = $httpClient->post($url, $data);
        } else {
            $response = $httpClient->get($url);
        }

        return $response['body'];
    }
}