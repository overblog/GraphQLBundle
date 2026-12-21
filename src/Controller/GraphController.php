<?php

declare(strict_types=1);

namespace Overblog\GraphQLBundle\Controller;

use GraphQL\Error\SyntaxError;
use GraphQL\Language\Parser as GraphQLParser;
use GraphQL\Utils\AST;
use Overblog\GraphQLBundle\Request\BatchParser;
use Overblog\GraphQLBundle\Request\Executor;
use Overblog\GraphQLBundle\Request\Parser;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;

use function in_array;
use function is_string;
use function sprintf;

final class GraphController
{
    private BatchParser $batchParser;
    private Executor $requestExecutor;
    private Parser $requestParser;
    private bool $shouldHandleCORS;
    private bool $useApolloBatchingMethod;

    public function __construct(
        BatchParser $batchParser,
        Executor $requestExecutor,
        Parser $requestParser,
        bool $shouldHandleCORS,
        string $graphQLBatchingMethod
    ) {
        $this->batchParser = $batchParser;
        $this->requestExecutor = $requestExecutor;
        $this->requestParser = $requestParser;
        $this->shouldHandleCORS = $shouldHandleCORS;
        $this->useApolloBatchingMethod = 'apollo' === $graphQLBatchingMethod;
    }

    /**
     * @return JsonResponse|Response
     */
    public function endpointAction(Request $request, ?string $schemaName = null)
    {
        return $this->createResponse($request, $schemaName, false);
    }

    /**
     * @return JsonResponse|Response
     */
    public function batchEndpointAction(Request $request, ?string $schemaName = null)
    {
        return $this->createResponse($request, $schemaName, true);
    }

    /**
     * @return JsonResponse|Response
     */
    private function createResponse(Request $request, ?string $schemaName, bool $batched)
    {
        if ('OPTIONS' === $request->getMethod()) {
            $response = new JsonResponse([], 200);
        } else {
            if (!in_array($request->getMethod(), ['POST', 'GET'])) {
                $response = new JsonResponse('', 405, ['Allow' => 'OPTIONS, GET, POST']);
            } else {
                try {
                    $payload = $this->processQuery($request, $schemaName, $batched);
                    $response = new JsonResponse('', 200);
                    $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_PRESERVE_ZERO_FRACTION);
                    $response->setData($payload);
                } catch (MethodNotAllowedHttpException $exception) {
                    $response = new JsonResponse(['errors' => [['message' => $exception->getMessage()]]], 405, $exception->getHeaders());
                }
            }
        }
        $this->addCORSHeadersIfNeeded($response, $request);

        return $response;
    }

    private function addCORSHeadersIfNeeded(Response $response, Request $request): void
    {
        if ($this->shouldHandleCORS && $request->headers->has('Origin')) {
            $response->headers->set('Access-Control-Allow-Origin', $request->headers->get('Origin'), true);
            $response->headers->set('Access-Control-Allow-Credentials', 'true', true);
            $response->headers->set('Access-Control-Allow-Headers', 'Content-Type, Authorization', true);
            $response->headers->set('Access-Control-Allow-Methods', 'OPTIONS, GET, POST', true);
            $response->headers->set('Access-Control-Max-Age', '3600', true);
        }
    }

    private function processQuery(Request $request, ?string $schemaName, bool $batched): array
    {
        if ($batched) {
            $payload = $this->processBatchQuery($request, $schemaName);
        } else {
            $payload = $this->processNormalQuery($request, $schemaName);
        }

        return $payload;
    }

    private function processBatchQuery(Request $request, ?string $schemaName = null): array
    {
        $queries = $this->batchParser->parse($request);

        foreach ($queries as $query) {
            $this->denyNonQueryOperationOverGet($request, $query);
        }

        $payloads = [];

        foreach ($queries as $query) {
            $payload = $this->requestExecutor
                ->execute($schemaName, $query)
                ->toArray();
            if (!$this->useApolloBatchingMethod) {
                $payload = ['id' => $query['id'], 'payload' => $payload];
            }
            $payloads[] = $payload;
        }

        return $payloads;
    }

    private function processNormalQuery(Request $request, ?string $schemaName = null): array
    {
        $params = $this->requestParser->parse($request);
        $this->denyNonQueryOperationOverGet($request, $params);

        return $this->requestExecutor->execute($schemaName, $params)->toArray();
    }

    private function denyNonQueryOperationOverGet(Request $request, array $params): void
    {
        if ('GET' !== $request->getMethod()) {
            return;
        }

        $query = $params[Parser::PARAM_QUERY] ?? null;
        if (!is_string($query)) {
            return;
        }

        try {
            $document = GraphQLParser::parse($query);
        } catch (SyntaxError) {
            return;
        }

        $operationName = $params[Parser::PARAM_OPERATION_NAME] ?? null;
        $operation = AST::getOperationAST($document, is_string($operationName) ? $operationName : null);
        if (null !== $operation && 'query' !== $operation->operation) {
            throw new MethodNotAllowedHttpException(['OPTIONS', 'GET', 'POST'], sprintf('Can only perform a %s operation from a POST request.', $operation->operation));
        }
    }
}
