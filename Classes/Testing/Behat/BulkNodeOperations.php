<?php

declare(strict_types=1);

namespace Neos\ContentRepository\BenchmarkTests\Testing\Behat;

use Behat\Behat\Hook\Scope\AfterFeatureScope;
use Behat\Hook\AfterFeature;
use Behat\Hook\AfterSuite;
use Behat\Step\When;
use Neos\ContentRepository\BenchmarkTests\BenchmarkCommandExecutionTime;
use Neos\ContentRepository\BenchmarkTests\BenchmarkContentGraphQueryTime;
use Neos\ContentRepository\BenchmarkTests\BenchmarkSample;
use Neos\ContentRepository\BenchmarkTests\BenchmarkSubgraphQueryTime;
use Neos\ContentRepository\Core\DimensionSpace\OriginDimensionSpacePoint;
use Neos\ContentRepository\Core\Feature\NodeCreation\Command\CreateNodeAggregateWithNode;
use Neos\ContentRepository\Core\Feature\NodeMove\Command\MoveNodeAggregate;
use Neos\ContentRepository\Core\Feature\NodeMove\Dto\RelationDistributionStrategy;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Command\SetNodeReferences;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesForName;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferencesToWrite;
use Neos\ContentRepository\Core\Feature\NodeReferencing\Dto\NodeReferenceToWrite;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Command\TagSubtree;
use Neos\ContentRepository\Core\Feature\SubtreeTagging\Dto\SubtreeTag;
use Neos\ContentRepository\Core\NodeType\NodeTypeName;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindAncestorNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindBackReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindChildNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindDescendantNodesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindReferencesFilter;
use Neos\ContentRepository\Core\Projection\ContentGraph\Filter\FindSubtreeFilter;
use Neos\ContentRepository\Core\SharedModel\Node\NodeAggregateId;
use Neos\ContentRepository\Core\SharedModel\Node\NodeVariantSelectionStrategy;
use Neos\ContentRepository\Core\SharedModel\Node\ReferenceName;
use Neos\Utility\Files;

trait BulkNodeOperations
{
    #[When('I create descendants of node :parentNodeAggregateId of type :nodeTypeName and depth :depth and breadth :breadth as sample :sampleName')]
    public function createDescendants(string $parentNodeAggregateId, string $nodeTypeName, int $depth, int $breadth, string $sampleName): void
    {
        $nodeNumber = 0;
        $now = microtime(true);
        // create an additional node as deterministic and viable reference target
        $this->requireCurrentContentRepository()->handle(
            CreateNodeAggregateWithNode::create(
                workspaceName: $this->requireCurrentWorkspaceName(),
                nodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-' . $nodeNumber),
                nodeTypeName: NodeTypeName::fromString($nodeTypeName),
                originDimensionSpacePoint: OriginDimensionSpacePoint::fromDimensionSpacePoint($this->requireCurrentDimensionSpacePoint()),
                parentNodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId),
            )
        );
        $nodeNumber++;
        $this->createDescendantNodes(
            baseNodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId),
            parentNodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-0'),
            nodeTypeName: NodeTypeName::fromString($nodeTypeName),
            depth: $depth,
            breadth: $breadth,
            currentDepth: 1,
            nodeNumber: $nodeNumber,
        );
        $commandRuntime = (int)((microtime(true) - $now) * 1000);

        $addSubtreeTagRuntime = self::measureInMicroseconds(
            function () use ($parentNodeAggregateId) {
                foreach ([$parentNodeAggregateId . '-0', $parentNodeAggregateId] as $nodeAggregateIdToTag) {
                    foreach (['something', 'disabled'] as $tag) {
                        $this->requireCurrentContentRepository()->handle(
                            TagSubtree::create(
                                $this->requireCurrentWorkspaceName(),
                                NodeAggregateId::fromString($nodeAggregateIdToTag),
                                $this->requireCurrentDimensionSpacePoint(),
                                NodeVariantSelectionStrategy::STRATEGY_ALL_VARIANTS,
                                SubtreeTag::fromString($tag)
                            )
                        );
                    }
                }
            }
        );

        $nodeOnTwoLevelsAboveLeavesIfPossible = NodeAggregateId::fromString($parentNodeAggregateId . '-' . ($depth - min($depth, 2)));
        $nodeLevelTwo = NodeAggregateId::fromString($parentNodeAggregateId . '-2');

        // ToDo include default subtree tag filtering to align to real world
        $subgraphQueryTime = new BenchmarkSubgraphQueryTime(
            idQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findNodeById(
                    NodeAggregateId::fromString($parentNodeAggregateId)
                ) !== null ?: throw new \RuntimeException('FindById query failed')
            ),
            childrenQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findChildNodes(
                    NodeAggregateId::fromString($parentNodeAggregateId)
                    , FindChildNodesFilter::create()
                )->count() > 0 ?: throw new \RuntimeException('Children query failed')
            ),
            parentQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findParentNode(
                    NodeAggregateId::fromString($parentNodeAggregateId . '-1')
                ) !== null ?: throw new \RuntimeException('Parent query failed')
            ),
            descendantsQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findDescendantNodes(
                    $nodeOnTwoLevelsAboveLeavesIfPossible,
                    FindDescendantNodesFilter::create()
                )->count() > 0 ?: throw new \RuntimeException('Descendents query failed')
            ),
            subtreeQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findSubtree(
                    $nodeOnTwoLevelsAboveLeavesIfPossible,
                    FindSubtreeFilter::create()
                )->children->count() > 0 ?: throw new \RuntimeException('Subtree query failed')
            ),
            ancestorsQueryTime: self::measureAverageInMicroseconds(
                // nodeNumber "2" because we are looking for a node on level 2 with 2 parents
                fn () => $this->getCurrentSubgraph()->findAncestorNodes(
                    $nodeLevelTwo,
                    FindAncestorNodesFilter::create()
                )->count() > 0 ?: throw new \RuntimeException('Ancestor query failed')
            ),
            referenceQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findReferences(
                    nodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-' . ($nodeNumber - 1)),
                    filter: FindReferencesFilter::create(referenceName: ReferenceName::fromString('reference'))
                )->count() > 0 ?: throw new \RuntimeException('Reference query failed'),
            ),
            backReferenceQueryTime: self::measureAverageInMicroseconds(
                fn () => $this->getCurrentSubgraph()->findBackReferences(
                    nodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-' . '0'),
                    filter: FindBackReferencesFilter::create(referenceName: ReferenceName::fromString('reference'))
                )->count() > 0 ?: throw new \RuntimeException('BackReference query failed'),
            )
        );

        $contentGraph = $this->requireCurrentContentRepository()->getContentGraph($this->requireCurrentWorkspaceName());
        $contentGraphQueryTime = new BenchmarkContentGraphQueryTime(
            idQueryTime: self::measureAverageInMicroseconds(
                fn () => $contentGraph->findNodeAggregateById(
                    NodeAggregateId::fromString($parentNodeAggregateId)
                ) !== null ?: throw new \RuntimeException('FindById query failed')
            ),
            childrenQueryTime: self::measureAverageInMicroseconds(
                fn () => $contentGraph->findChildNodeAggregates(
                    NodeAggregateId::fromString($parentNodeAggregateId)
                )->count() > 0 ?: throw new \RuntimeException('Children query failed')
            ),
            parentQueryTime: self::measureAverageInMicroseconds(
                fn () => $contentGraph->findParentNodeAggregates(
                    $nodeLevelTwo
                ) !== null ?: throw new \RuntimeException('Parent query failed')
            ),
            ancestorsQueryTime: self::measureAverageInMicroseconds(
                fn () => $contentGraph->findAncestorNodeAggregateIds(
                    $nodeLevelTwo
                )->count() > 0 ?: throw new \RuntimeException('Ancestor query failed')
            ),
            taggedByQueryTime: self::measureAverageInMicroseconds(
                fn () => $contentGraph->findNodeAggregatesTaggedBy(
                    SubtreeTag::fromString('disabled')
                )
            ),
        );

        // Create a target node to move to
        $this->requireCurrentContentRepository()->handle(
            CreateNodeAggregateWithNode::create(
                workspaceName: $this->requireCurrentWorkspaceName(),
                nodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-move-target'),
                nodeTypeName: NodeTypeName::fromString($nodeTypeName),
                originDimensionSpacePoint: OriginDimensionSpacePoint::fromDimensionSpacePoint($this->requireCurrentDimensionSpacePoint()),
                parentNodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId),
            )
        );
        $commandExecutionTime = new BenchmarkCommandExecutionTime(
            moveNodeRuntime: self::measureInMicroseconds(
                fn () => $this->requireCurrentContentRepository()->handle(
                    MoveNodeAggregate::create(
                        workspaceName: $this->requireCurrentWorkspaceName(),
                        dimensionSpacePoint: $this->requireCurrentDimensionSpacePoint(),
                        nodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-0'),
                        relationDistributionStrategy: RelationDistributionStrategy::default(),
                        newParentNodeAggregateId: NodeAggregateId::fromString($parentNodeAggregateId . '-move-target'),
                    )
                )
            ),
            addSubtreeTagRuntime: $addSubtreeTagRuntime,
        );

        BenchmarkSampleStaticRegistry::addSample(
            sampleName: $sampleName,
            sample: new BenchmarkSample(
                name: $sampleName,
                depth: $depth,
                breadth: $breadth,
                commandRuntime: $commandRuntime,
                subgraphQueryTime: $subgraphQueryTime,
                contentGraphQueryTime: $contentGraphQueryTime,
                commandExecutionTime: $commandExecutionTime,
            )
        );
    }

    public static function measureInMicroseconds(\Closure $fn): int
    {
        $now = microtime(true);
        $fn();
        return (int)((microtime(true) - $now) * 1000000);
    }

    public static function measureAverageInMicroseconds(\Closure $fn): int
    {
        $ITERATIONS = 6;
        $now = microtime(true);
        for ($i = 0; $i < $ITERATIONS; $i++) {
            $fn();
        }
        $time = (int)(((microtime(true) - $now) / $ITERATIONS) * 1000000);
        return $time;
    }

    #[AfterFeature]
    public static function writeAbsoluteTime(AfterFeatureScope $ctx): void
    {
        if ($ctx->getFeature()->getFile() === null) {
            throw new \RuntimeException('Fatal, expects file for feature', 1781889609);
        }
        $featureName = pathinfo($ctx->getFeature()->getFile(), PATHINFO_FILENAME);

        /** @phpstan-ignore-next-line constant.notfound */
        Files::createDirectoryRecursively($dir = FLOW_PATH_DATA . 'Benchmark-' . getmypid());

        file_put_contents($dir . '/' . $featureName . '.json', json_encode(BenchmarkSampleStaticRegistry::getSamples(), JSON_PRETTY_PRINT));
    }

    #[AfterSuite]
    public static function printWhereBenchmarksWereWritten(): void
    {
        fputs(STDOUT, sprintf(
            "\n\n\nAbsolute times written to '%s'\nUse 'flow crbenchmark:compare Benchmark-Base %s' to compare two sets.\n",
            /** @phpstan-ignore-next-line constant.notfound */
            FLOW_PATH_DATA . 'Benchmark-' . getmypid(),
            'Benchmark-' . getmypid()
        ));
    }

    private function createDescendantNodes(NodeAggregateId $baseNodeAggregateId, NodeAggregateId $parentNodeAggregateId, NodeTypeName $nodeTypeName, int $depth, int $breadth, int $currentDepth, int &$nodeNumber): void
    {
        // TODO Using non uuid node aggregate id might be harder for the database to optimise? -> use pure UUIDs in testcase?
        for ($i = 1; $i <= $breadth; $i++) {
            $nodeAggregateId = NodeAggregateId::fromString($baseNodeAggregateId . '-' . $nodeNumber);
            $this->requireCurrentContentRepository()->handle(
                CreateNodeAggregateWithNode::create(
                    workspaceName: $this->requireCurrentWorkspaceName(),
                    nodeAggregateId: $nodeAggregateId,
                    nodeTypeName: $nodeTypeName,
                    originDimensionSpacePoint: OriginDimensionSpacePoint::fromDimensionSpacePoint($this->requireCurrentDimensionSpacePoint()),
                    parentNodeAggregateId: $parentNodeAggregateId,
                )
            );
            $this->requireCurrentContentRepository()->handle(
                SetNodeReferences::create(
                    workspaceName: $this->requireCurrentWorkspaceName(),
                    sourceNodeAggregateId: $nodeAggregateId,
                    sourceOriginDimensionSpacePoint: OriginDimensionSpacePoint::fromDimensionSpacePoint($this->requireCurrentDimensionSpacePoint()),
                    references: NodeReferencesToWrite::create(
                        NodeReferencesForName::fromReferences(
                            name: ReferenceName::fromString('reference'),
                            references: [
                                NodeReferenceToWrite::fromTarget(NodeAggregateId::fromString($baseNodeAggregateId->value . '-0')),
                            ],
                        )
                    ),
                ),
            );
            $nodeNumber++;
            if ($currentDepth < $depth) {
                $this->createDescendantNodes(
                    baseNodeAggregateId: $baseNodeAggregateId,
                    parentNodeAggregateId: $nodeAggregateId,
                    nodeTypeName: $nodeTypeName,
                    depth: $depth,
                    breadth: $breadth,
                    currentDepth: $currentDepth + 1,
                    nodeNumber: $nodeNumber,
                );
            }
        }
    }
}
