<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Elastic\Elasticsearch\Response\Elasticsearch;
use Elastic\Elasticsearch\Traits\EndpointTrait;
use Elastica\Index;
use FOS\ElasticaBundle\Elastica\Client;

final readonly class ElasticSearchClient
{
    use EndpointTrait;

    public function __construct(
        private Client $client,
        private Index $assetIndex,
        private Index $collectionIndex,
        private Index $attributeEntityIndex,
        private PopulateWriteJournal $populateWriteJournal,
    ) {
    }

    /**
     * @param array<string, mixed>|null   $query
     * @param string|array<string, mixed> $script
     * @param bool                        $refresh makes the changes visible to the searches before returning
     */
    public function updateByQuery(string $indexName, ?array $query, string|array $script, bool $refresh = false): void
    {
        $index = $this->getIndexName($indexName);

        $data = ['script' => $script];
        if (!empty($query)) {
            $data['query'] = $query;
        }

        $this->populateWriteJournal->recordQuery(self::getLogicalIndexName($indexName), PopulateWriteJournal::QUERY_UPDATE, $data);

        $this->request($index.'/_refresh');
        $this->request($index.'/_update_by_query?conflicts=proceed'.($refresh ? '&refresh=true' : ''), $data);
    }

    /**
     * @param array<string, mixed> $query
     * @param bool                 $proceedOnConflicts skips the documents changed or already deleted meanwhile, instead of failing
     * @param bool                 $refresh            makes the deletion visible to the searches before returning
     */
    public function deleteByQuery(string $indexName, array $query, bool $proceedOnConflicts = false, bool $refresh = false): void
    {
        $index = $this->getIndexName($indexName);
        $data = [
            'query' => $query,
        ];

        $this->populateWriteJournal->recordQuery(self::getLogicalIndexName($indexName), PopulateWriteJournal::QUERY_DELETE, $data);

        $parameters = [];
        if ($proceedOnConflicts) {
            $parameters['conflicts'] = 'proceed';
        }
        if ($refresh) {
            $parameters['refresh'] = 'true';
            // A document changed since the last refresh would be a version conflict
            $this->request($index.'/_refresh');
        }

        $this->request($index.'/_delete_by_query'.($parameters ? '?'.http_build_query($parameters) : ''), $data);
    }

    /**
     * "attributeEntity" => "attribute_entity".
     */
    private static function getLogicalIndexName(string $key): string
    {
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', $key));
    }

    public function getIndexName(string $key): string
    {
        return $this->{$key.'Index'}->getName();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function request(string $path, array $data = [], string $method = 'POST'): Elasticsearch
    {
        $request = $this->createRequest(
            $method,
            $path,
            [
                'Content-Type' => 'application/json',
                'Accept' => 'application/json',
            ],
            $data
        );

        return $this->client->sendRequest($request);
    }
}
