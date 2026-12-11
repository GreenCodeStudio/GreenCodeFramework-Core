<?php

namespace Core\Routing;

use Authorization\Authorization;
use Authorization\Exceptions\UnauthorizedException;
use Core\Exceptions\NotFoundException;
use ExternalApplication\Repository\ExternalApplicationRepository;
use mindplay\annotations\Annotations;

class McpRouter extends Router
{
    private bool $allowNotLogged;
    private $responses = [];

    public function findController()
    {
        //doNothing
    }

    var $controllerType = 'Api';

    public function invoke()
    {
        if (explode('?', $this->url)[0] == '/mcp') {
            $request = json_decode(file_get_contents('php://input'));
            if (empty($request->jsonrpc) || $request->jsonrpc != "2.0")
                throw new \Exception('Invalid request');
            if (empty($request->method))
                throw new \Exception('Invalid request');
            try {
                $result = $this->executeMethod($request->method, $request->params);
                $this->responses[] = [
                    'jsonrpc' => '2.0',
                    'result' => $result,
                    'id' => $request->id ?? null
                ];
            } catch (\Throwable $ex) {
                $this->responses[] = [
                    'jsonrpc' => '2.0',
                    'error' => [
                        'code' => -32000,
                        'message' => 'unknown error'
                    ],
                    'id' => $request->id ?? null
                ];
            }
        }
    }

    public function sendBackSuccess()
    {
        header('Content-Type: application/json');
        foreach ($this->responses as $response) {
            echo json_encode($response);
        }
    }

    private function executeMethod($method, $params)
    {
        if ($method == 'server/discover') {
            return [
                "resultType" => "complete",
                "supportedVersions" => ["2026-07-28"],
                "capabilities" => [
                    "tools" => (object)[]
                ],
                "cacheScope" => "private",
                "ttlMs" => 60000,
                "_meta" => [
                    "io.modelcontextprotocol/serverInfo" => [
                        "name" => "app",
                        "version" => "1.0.0"
                    ]
                ],
            ];
        } else if ($method == 'tools/list') {
            $tools = [];
            $controllers = (new ApiRouter())->listControllers();
            foreach ($controllers as $controller) {
                foreach ($controller->methods as $method) {
                    foreach ($method->annotations as $annotation) {
                        if ($annotation instanceof \ApiEndpointAnnotation || $annotation instanceof \ApiEndpoint) {
                            $tools[] = [
                                "name" => $controller->name.'/'.$method->name,
                                "title" => $controller->name.'/'.$method->name,
                                "description" => $annotation->description ?? "",
                                "inputSchema" => [
                                    'type' => 'object',
                                    'properties' => (object)[
                                    ]
                                ],
//                                "annotations" => [
//                                    "readOnlyHint" => true,
//                                    "destructiveHint" => false,
//                                    "idempotentHint" => true,
//                                    "openWorldHint" => false
//                                ],
                            ];
                        }
                    }
                }
            }
            return [
                "resultType" => "complete",
                'ttlMs' => 600000,
                'cacheScope' => 'private',
                "tools" => $tools
            ];
        } else if ($method == 'tools/call') {
            self::initAnnotationsCache();
            [$this->controllerName, $this->methodName] = explode('/', $params->name);
            $this->args = [];
            $this->prepareController();
            $this->prepareMethod();
            $methodReflection = new \ReflectionMethod($this->controller, $this->methodName);
            $annotations = Annotations::ofMethod($this->controller, $this->methodName);
            $attributes = $methodReflection->getAttributes();
            $annotation = null;
            foreach ([...$attributes, ...$annotations] as $x) {
                if ($x instanceof \ApiEndpointAnnotation || $x instanceof \ApiEndpoint) {
                    $annotation = $x;
                }
            }
            $this->allowNotLogged = $annotation?->allowNotLogged ?? false;
            $this->runMethod();
            return [
                "resultType" => "complete",
                "content" => [],
                "structuredContent" => $this->returned
            ];
        } else {
            throw new NotFoundException();
        }
    }

    protected function runMethod()
    {
        $application = $this->getApplication();

        if (empty($application) && !$this->allowNotLogged) {
            throw new UnauthorizedException();
        }
        if ($application) {
            Authorization::loginAsApp($application);
        }
        parent::runMethod();
    }

    private function getApplication()
    {
        if (!class_exists(ExternalApplicationRepository::class))
            return throw new \Exception('ExternalApplicationRepository not installed');
        return (new ExternalApplicationRepository())->getByToken($this->getBearerToken());
    }

    private function getBearerToken()
    {
        if (!empty($_GET['authorization'])) {
            return $_GET['authorization'];
        } else {
            return str_replace('Bearer ', '', $_SERVER['HTTP_AUTHORIZATION']);
        }
    }
}
