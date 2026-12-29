<?php
declare(strict_types=1);

namespace KramKit\AdminActivityLog\Plugin\Capture;

use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\OperationDefinitionNode;
use KramKit\AdminActivityLog\Model\Capture\Context;
use KramKit\AdminActivityLog\Model\Capture\OperationJournal;
use Magento\Framework\GraphQl\Query\QueryProcessor;
use Magento\Framework\GraphQl\Query\Resolver\ContextInterface;
use Magento\Framework\GraphQl\Schema;

class CaptureGraphQlMutation
{
    public function __construct(
        private readonly Context $context,
        private readonly OperationJournal $operations
    ) {
    }

    public function aroundProcess(
        QueryProcessor $subject,
        callable $proceed,
        Schema $schema,
        DocumentNode|string $source,
        ?ContextInterface $contextValue = null,
        ?array $variableValues = null,
        ?string $operationName = null
    ): array {
        $operation = static fn () => $proceed($schema, $source, $contextValue, $variableValues, $operationName);
        if (!$source instanceof DocumentNode || !$this->isMutation($source, $operationName) || !$this->context->canCapture()) {
            return $operation();
        }

        return $this->operations->run(
            'graphql_mutation',
            $operation,
            succeeded: static fn (array $result): bool => empty($result['errors'])
        );
    }

    private function isMutation(DocumentNode $document, ?string $name): bool
    {
        foreach ($document->definitions as $definition) {
            if ($definition instanceof OperationDefinitionNode && $definition->operation === 'mutation'
                && ($name === null || $name === $definition->name?->value)
            ) {
                return true;
            }
        }

        return false;
    }
}
