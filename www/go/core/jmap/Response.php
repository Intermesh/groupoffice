<?php
namespace go\core\jmap;

use go\core\http\Response as HttpResponse;
use go\core\util\ArrayObject;

/**
 * JMAP Response object
 * 
 * Uses application/json and formats every method output according to the JSON spec.
 */
class Response extends HttpResponse
{
	
	private $clientCallId;
	
	private $methodName;
	
	private $data = null;

	/**
	 * Responses of implicit method calls, see {@see addFollowUp()}
	 *
	 * @var array<array{string, mixed}>
	 */
	private array $followUps = [];
	
	public function __construct() {
		parent::__construct();
		$this->setHeader('Content-Type', 'application/json;charset=utf-8');
		$this->setHeader('Cache-Control', 'no-cache, no-store, must-revalidate');
		$this->setHeader('Pragma', 'no-cache');
		$this->setHeader('Expires', '01-07-2003 12:00:00 GMT');
	}

//	protected function sendSecurityHeaders()
//	{
//		//no headers needed for JMAP
//		$this->sendCorsHeaders();
//	}

	/**
	 * Output a response
	 * 
	 * @param array|null|ArrayObject $responseData eg. ['resultName, ['data']];
	 */
	public function addResponse($responseData = null) {
		$this->data[] = [$this->methodName,  $responseData, $this->clientCallId];
		
		if($this->methodName != "community/dev/Debugger/get") {
			go()->getDebugger()->debug("response:",0, false);
			go()->getDebugger()->debug($responseData,0, false);
		}			
	}
	
	/**
	 * Add the response of a method call that the current method makes implicitly
	 *
	 * Like the "Email/set" that "EmailSubmission/set" makes (RFC 8621): its response must follow the response of the
	 * current method, with the same client call ID. The router adds it after that response, or leaves it out when the
	 * method fails.
	 *
	 * @param string $methodName The name of the response, eg. "Email/set"
	 * @param array|ArrayObject $responseData
	 */
	public function addFollowUp(string $methodName, $responseData): void
	{
		$this->followUps[] = [$methodName, $responseData];
	}

	/**
	 * Add the responses of {@see addFollowUp()}, or leave them out
	 *
	 * Called by the router after the current method.
	 */
	public function flushFollowUps(bool $add = true): void
	{
		$followUps = $this->followUps;
		$this->followUps = [];
		if (!$add) {
			return;
		}
		$methodName = $this->methodName;
		foreach ($followUps as [$name, $responseData]) {
			$this->methodName = $name;
			$this->addResponse($responseData);
		}
		$this->methodName = $methodName;
	}

	/**
	 * Output an error
	 * 
	 * @param array|null $responseData eg. ['resultName, ['data']];
	 */
	public function addError(array|null $responseData = null) {
		$this->data[] = ["error",  $responseData, $this->clientCallId];

		go()->getDebugger()->debug("response:",0, false);
		go()->getDebugger()->error($responseData,0, false);
	}
	
	/**
	 * 
	 * Array of responses.
	 * 
	 * [
	 *	['resultName, ['data'], 'clientCallId'],
	 *  ['resultName, ['data'], 'clientCallId'],
	 * ]
	 * 
	 * @return array
	 */
	public function getData(): array
	{
		return $this->data;
	}

	/**
	 * The client call ID is passed by the router. It needs to be appended to
	 * every response.
	 *
	 * @param string $methodName
	 * @param string $clientCallId
	 */
	public function setClientCall(string $methodName, string $clientCallId) {
		$this->clientCallId = $clientCallId;
		$this->methodName = $methodName;
	}
	
	public function output($data = null) {
		
		if(isset($data)) {
			$this->addResponse($data);
		}
	
		parent::output($this->data);
	}
}
