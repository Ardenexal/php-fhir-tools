<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml;

use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationDebugInfo;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRSerializationException;
use Ardenexal\FHIRTools\Component\Metadata\UnknownInput;
use Ardenexal\FHIRTools\Component\Metadata\FHIRIGTypeRegistry;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRTypeResolverInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRMetadataExtractorInterface;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Common\AbstractFHIRNormalizer;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKind;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProvider;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProviderInterface;

/**
 * XML normalizer for FHIR resource classes.
 *
 * @author Ardenexal
 */
class FHIRResourceXmlNormalizer extends AbstractFHIRNormalizer
{
    use ThreadsXmlSourceElement;

    public function __construct(
        FHIRMetadataExtractorInterface $metadataExtractor,
        private readonly FHIRTypeResolverInterface $typeResolver,
        ?NormalizerInterface $normalizer = null,
        ?DenormalizerInterface $denormalizer = null,
        string $fhirVersion = 'R4',
        ?FHIRIGTypeRegistry $igTypeRegistry = null,
        private readonly FHIRStructureKindProviderInterface $structureKinds = new FHIRStructureKindProvider(),
    ) {
        parent::__construct($metadataExtractor, $normalizer, $denormalizer, $fhirVersion, $igTypeRegistry);
    }

    /**
     * {@inheritDoc}
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|string|int|float|bool|\ArrayObject<string, mixed>|null
     */
    public function normalize(mixed $object, ?string $format = null, array $context = []): array|string|int|float|bool|\ArrayObject|null
    {
        if (!is_object($object)) {
            throw new InvalidArgumentException('Expected object, got ' . gettype($object));
        }

        if (!$this->metadataExtractor->isResource($object)) {
            throw new InvalidArgumentException('Object is not a FHIR resource');
        }

        $resourceType = $this->metadataExtractor->extractResourceType($object);
        if ($resourceType === null) {
            throw new InvalidArgumentException('Could not extract resource type from object');
        }

        $fhirContext = FHIRSerializationContext::fromSymfonyContext($context);

        $debugInfo = null;
        if ($fhirContext->enableDebugInfo) {
            $debugInfo = FHIRSerializationDebugInfo::forNormalization('xml', null, get_class($object), self::class, $context);
        }

        try {
            $result = $this->normalizeForXML($object, $resourceType, $fhirContext, $context);

            if ($debugInfo !== null) {
                $context['fhir_debug_info'] = $debugInfo->completed();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof FHIRSerializationException || $e instanceof InvalidArgumentException) {
                throw $e;
            }

            throw FHIRSerializationException::formatError('xml', $e->getMessage(), ['object_type' => get_class($object), 'resource_type' => $resourceType]);
        }
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if ($format !== 'xml') {
            return false;
        }

        if (!is_object($data)) {
            return false;
        }

        return $this->metadataExtractor->isResource($data);
    }

    /**
     * {@inheritDoc}
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        $fhirContext = FHIRSerializationContext::fromSymfonyContext($context);

        // A resource with no child elements, `<Patient xmlns="http://hl7.org/fhir"/>`, decodes to an
        // empty string rather than an array.
        if (self::isEmptyXmlElement($data)) {
            $data = [];
        }

        if (!is_array($data)) {
            throw new NotNormalizableValueException('Expected array, got ' . gettype($data));
        }

        $debugInfo = null;
        if ($fhirContext->enableDebugInfo) {
            $debugInfo = FHIRSerializationDebugInfo::forDenormalization('xml', null, $type, self::class, $context);
        }

        try {
            $result = $this->denormalizeFromXML($data, $type, $fhirContext, $context);

            if ($debugInfo !== null) {
                $context['fhir_debug_info'] = $debugInfo->completed();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof FHIRSerializationException || $e instanceof NotNormalizableValueException) {
                throw $e;
            }

            throw FHIRSerializationException::formatError('xml', $e->getMessage(), ['target_type' => $type, 'data_keys' => array_keys($data)]);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        if ($format !== 'xml') {
            return false;
        }

        // An empty resource element still claims its type; see denormalize().
        if (!is_array($data) && !self::isEmptyXmlElement($data)) {
            return false;
        }

        static $cache = [];
        if (array_key_exists($type, $cache)) {
            return $cache[$type];
        }

        try {
            /** @var class-string $type */

            // Walks past any other kind: only a resource ancestor answers this question.
            if ($this->structureKinds->nearestKindAmong($type, FHIRStructureKind::Resource) !== null) {
                return $cache[$type] = true;
            }

            return $cache[$type] = false;
        } catch (\ReflectionException) {
            return $cache[$type] = false;
        }
    }

    /**
     * {@inheritDoc}
     */
    public function getSupportedTypes(?string $format): array
    {
        return ['object' => true];
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function normalizeForXML(object $object, string $resourceType, FHIRSerializationContext $fhirContext, array $context): array
    {
        $data = [];

        if ($fhirContext->enableXmlNamespaces) {
            $data['@xmlns'] = 'http://hl7.org/fhir';
        }

        $metaMap = $this->getPropertyMetadataMap($object);

        // One read of the instance instead of a reflection lookup per declared property.
        $values = self::modelAccessor()->initializedPublicValues($object);

        foreach (self::modelAccessor()->publicPropertyNames($object) as $propertyName) {
            if ($propertyName === 'resourceType') {
                continue;
            }

            // Unwritten and explicitly null both read as null, and shouldOmitValue below treats them
            // the same: every emit branch guards against null regardless of the omitNullValues option.
            $value = $values[$propertyName] ?? null;

            if ($this->shouldOmitValue($value, $fhirContext)) {
                continue;
            }

            $meta   = $metaMap[$propertyName] ?? null;
            $xmlKey = $meta !== null ? ($meta->jsonKey ?? $propertyName) : $propertyName;

            if ($meta !== null && $meta->isChoice && !empty($meta->variants)) {
                $choiceMatch = $this->resolveChoiceVariant($value, $meta->variants);
                if ($choiceMatch !== null) {
                    [, $resolvedKey]              = $choiceMatch;
                    $xmlKey                       = $resolvedKey;
                    if ($this->isPrimitiveWithExtensions($value)) {
                        $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $context, $fhirContext->includeExtensions);
                        if ($normalizedValue !== null) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    } elseif (is_scalar($value)) {
                        $data[$xmlKey] = $this->wrapScalarForXml($value);
                    } else {
                        $normalizedValue = $this->normalizer !== null
                            ? $this->normalizer->normalize($value, 'xml', $context)
                            : $this->normalizeBasicValue($value, 'xml', $context);
                        if ($normalizedValue !== null && !$this->shouldOmitValue($normalizedValue, $fhirContext)) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    }
                    continue;
                }
            }

            if ($meta !== null && $meta->propertyKind === 'resource') {
                $wrapped = $this->normalizePolymorphicResourcesXml($value, $meta, $context);
                if ($wrapped !== null) {
                    $data[$xmlKey] = $wrapped;
                }
                continue;
            }

            if (is_array($value) && ($meta?->propertyKind === 'primitive' || $meta?->propertyKind === 'scalar')) {
                $normalizedArray = $this->normalizePrimitiveArrayForXml($value, $context, $fhirContext->includeExtensions);
                if ($normalizedArray !== null) {
                    $data[$xmlKey] = $normalizedArray;
                }
            } elseif (is_array($value)) {
                $normalizedArray = $this->normalizeArrayForXML($value, $fhirContext, $context);
                if ($normalizedArray !== null) {
                    $data[$xmlKey] = $normalizedArray;
                }
            } elseif ($meta !== null && $meta->xmlSerializedName !== null && is_scalar($value)) {
                $data[$meta->xmlSerializedName] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
            } elseif ($this->isPrimitiveWithExtensions($value)) {
                $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $context, $fhirContext->includeExtensions);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            } else {
                if (is_scalar($value)) {
                    $normalizedValue = $this->wrapScalarForXml($value);
                } elseif ($this->normalizer !== null) {
                    $normalizedValue = $this->normalizer->normalize($value, 'xml', $context);
                } else {
                    $normalizedValue = $this->normalizeBasicValue($value, 'xml', $context);
                }

                if ($normalizedValue !== null && !$this->shouldOmitValue($normalizedValue, $fhirContext)) {
                    $data[$xmlKey] = $normalizedValue;
                }
            }
        }

        return $data;
    }

    /**
     * @param array<mixed>         $array
     * @param array<string, mixed> $context
     *
     * @return array<mixed>|null
     */
    private function normalizeArrayForXML(array $array, FHIRSerializationContext $fhirContext, array $context): ?array
    {
        if (empty($array)) {
            return null;
        }

        $result = [];

        foreach ($array as $item) {
            if ($this->shouldOmitValue($item, $fhirContext)) {
                continue;
            }

            $normalizedItem = $this->normalizer !== null
                ? $this->normalizer->normalize($item, 'xml', $context)
                : $this->normalizeBasicValue($item, 'xml', $context);

            if ($normalizedItem !== null) {
                $result[] = $normalizedItem;
            }
        }

        return empty($result) ? null : $result;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     */
    private function denormalizeFromXML(array $data, string $type, FHIRSerializationContext $fhirContext, array $context): mixed
    {
        $resolvedType  = $type;
        $sourceElement = $this->takeSourceElement($context);

        try {
            $object                = $this->instantiateWithDefaults($resolvedType);
            $metaMap               = $this->getPropertyMetadataMap($object);
            $unknownPropertyPolicy = $fhirContext->unknownElementPolicy;

            foreach ($data as $elementName => $value) {
                if (str_starts_with($elementName, '@') || str_starts_with($elementName, '#')) {
                    continue;
                }

                $hasProperty   = self::modelAccessor()->hasProperty($resolvedType, $elementName);
                $choiceMapping = !$hasProperty
                    ? $this->findChoicePropertyByKey($metaMap, $elementName, $resolvedType)
                    : null;

                // A boolean/integer/decimal element with an extension becomes its wrapper (#207).
                $extendedScalar = $this->denormalizeExtendedXmlScalar($object, $elementName, $choiceMapping, $value, $context);
                if ($extendedScalar !== null) {
                    self::modelAccessor()->writeValue($object, $extendedScalar[0], $extendedScalar[1]);
                    continue;
                }

                if ($choiceMapping !== null) {
                    [$propertyName, $phpType, $fhirType] = $choiceMapping;

                    if (self::modelAccessor()->hasProperty($resolvedType, $propertyName)) {
                        if ($this->denormalizer !== null && !$this->isBuiltinType($phpType)) {
                            $denormalizedValue = $this->denormalizer->denormalize($value, $phpType, 'xml', $context);
                        } else {
                            $this->recordMalformedScalar($object, $propertyName, $phpType, $value, 'xml');
                            $rawValue = $this->unwrapXmlValue($value, $phpType);

                            $denormalizedValue = match ($phpType) {
                                'int'   => (int) $rawValue,
                                'float' => (float) $rawValue,
                                'bool'  => filter_var($rawValue, FILTER_VALIDATE_BOOLEAN),
                                default => $rawValue,
                            };
                        }

                        self::modelAccessor()->writeValue($object, $propertyName, $denormalizedValue);
                        continue;
                    }
                }

                if ($hasProperty) {
                    $propertyType     = $this->getPropertyType($resolvedType, $elementName);
                    $propertyMetadata = $metaMap[$elementName] ?? null;
                    $phpItemClass     = $propertyMetadata?->phpItemClass;

                    if ($propertyMetadata !== null && $propertyMetadata->propertyKind === 'resource') {
                        if ($propertyMetadata->isArray) {
                            $items             = is_array($value) && !array_is_list($value) ? [$value] : (array) $value;
                            $denormalizedValue = [];
                            $wrappers          = $this->sourceChildrenNamed($sourceElement, $elementName);

                            foreach (array_values($items) as $index => $item) {
                                $resourceElementName = $this->extractResourceElementName($item);
                                if ($resourceElementName === null) {
                                    continue;
                                }

                                $resolvedClass = $this->typeResolver->resolveResourceType(['resourceType' => $resourceElementName]);

                                if ($resolvedClass !== null && $this->denormalizer !== null && is_array($item)) {
                                    $itemContext         = $this->withSourceElement($context, $this->wrappedResourceElement($wrappers[$index] ?? null, $resourceElementName));
                                    $denormalizedValue[] = $this->denormalizer->denormalize($item[$resourceElementName], $resolvedClass, 'xml', $itemContext);
                                }
                            }

                            self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                            continue;
                        }

                        $resourceElementName = $this->extractResourceElementName($value);
                        if ($resourceElementName !== null) {
                            $resolvedClass = $this->typeResolver->resolveResourceType(['resourceType' => $resourceElementName]);

                            if ($resolvedClass !== null && $this->denormalizer !== null) {
                                $wrapper           = $this->sourceChildrenNamed($sourceElement, $elementName)[0] ?? null;
                                $resourceContext   = $this->withSourceElement($context, $this->wrappedResourceElement($wrapper, $resourceElementName));
                                $denormalizedValue = $this->denormalizer->denormalize($value[$resourceElementName], $resolvedClass, 'xml', $resourceContext);
                                self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                                continue;
                            }
                        }
                    }

                    if ($propertyMetadata !== null
                        && ($propertyMetadata->propertyKind === 'extension' || $propertyMetadata->propertyKind === 'modifierExtension')
                        && $this->denormalizer !== null
                    ) {
                        $items = $this->unwrapXmlValue($value, 'array');
                        if (is_array($items) && !array_is_list($items)) {
                            $items = [$items];
                        }
                        $denormalizedValue = $this->denormalizeExtensionArray((array) $items, 'xml', $context);
                    } elseif ($phpItemClass !== null && $this->denormalizer !== null) {
                        $items = $this->unwrapXmlValue($value, 'array');
                        if (is_array($items) && !array_is_list($items)) {
                            $items = [$items];
                        }
                        // The element was present yet strips to nothing — `<entry><!-- c --></entry>`
                        // decodes to `[]` once comment nodes are dropped. That is one occurrence that
                        // was present and empty, not zero occurrences; iterating `[]` recorded no
                        // entry at all and lost the finding. See self::isEmptyXmlElement().
                        if ($items === []) {
                            $items = [''];
                        }
                        $denormalizedValue = [];
                        $sourceChildren    = $this->sourceChildrenNamed($sourceElement, $elementName);
                        foreach (array_values((array) $items) as $index => $item) {
                            $itemContext         = $this->withSourceElement($context, $sourceChildren[$index] ?? null);
                            $denormalizedValue[] = $this->denormalizer->denormalize($item, $phpItemClass, 'xml', $itemContext);
                        }
                    } elseif ($this->denormalizer !== null && $propertyType !== null && !$this->isBuiltinType($propertyType)) {
                        // Captured before the cardinality guard: that call is impure to PHPStan, which
                        // would otherwise widen $this->denormalizer back to nullable.
                        $denormalizer = $this->denormalizer;
                        self::assertSingleValuedElement($elementName, $value, $resolvedType);
                        $childContext      = $this->withSourceElement($context, $this->sourceChildrenNamed($sourceElement, $elementName)[0] ?? null);
                        $denormalizedValue = $denormalizer->denormalize($value, $propertyType, 'xml', $childContext);
                    } else {
                        $this->recordMalformedScalar($object, $elementName, $propertyType, $value, 'xml');
                        $denormalizedValue = $this->unwrapXmlValue($value, $propertyType);

                        // Primitive-with-extension: <field value="X"><extension .../></field> or
                        // extension-only: <field><extension .../></field> (data-absent).
                        // Only applies to scalar builtin types — array properties return a real PHP
                        // array from unwrapXmlValue and must not be treated as primitive-with-extension.
                        if (is_array($denormalizedValue) && $propertyType !== 'array') {
                            $rawValue          = isset($denormalizedValue['@value']) ? $denormalizedValue['@value'] : null;
                            $denormalizedValue = match ($propertyType) {
                                'bool'  => $rawValue !== null ? ($rawValue === 'true' || $rawValue === true) : null,
                                'int'   => $rawValue !== null ? (int) $rawValue : null,
                                'float' => $rawValue !== null ? (float) $rawValue : null,
                                default => $rawValue,
                            };
                        } else {
                            $scalarPhpType = $propertyMetadata?->phpItemClass;
                            if ($scalarPhpType === 'int') {
                                $denormalizedValue = (int) $denormalizedValue;
                            } elseif ($scalarPhpType === 'float') {
                                $denormalizedValue = (float) $denormalizedValue;
                            } elseif ($scalarPhpType === 'bool') {
                                $denormalizedValue = filter_var($denormalizedValue, FILTER_VALIDATE_BOOLEAN);
                            }
                        }
                    }

                    self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                } else {
                    $this->handleUnknownProperty($elementName, $value, $unknownPropertyPolicy, UnknownInput::FORMAT_XML, $object, $elementName);
                }
            }

            return $object;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $resolvedType, $e->getMessage()), 0, $e);
        }
    }
}
