<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml;

use Ardenexal\FHIRTools\Component\Metadata\UnknownInput;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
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
 * XML normalizer for FHIR backbone elements.
 *
 * @author Ardenexal
 */
class FHIRBackboneElementXmlNormalizer extends AbstractFHIRNormalizer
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

        if (!$this->metadataExtractor->isBackboneElement($object)) {
            throw new InvalidArgumentException('Object is not a FHIR backbone element');
        }

        return $this->normalizeForXML($object, FHIRSerializationContext::fromSymfonyContext($context), $context);
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if ($format !== 'xml') {
            return false;
        }

        if (!is_object($data)) {
            return false;
        }

        return $this->metadataExtractor->isBackboneElement($data);
    }

    /**
     * {@inheritDoc}
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        // A present-but-empty element (`<entry/>`) is a backbone with no children, not a missing one.
        // Reading it as such keeps the rest of the document available; ele-1 reports it.
        if (self::isEmptyXmlElement($data)) {
            $data = [];
        }

        if (!is_array($data)) {
            throw new NotNormalizableValueException('Expected array, got ' . gettype($data));
        }

        $sourceElement = $this->takeSourceElement($context);

        try {
            $object     = $this->instantiateWithConstructorDefaults($type);
            $metaMap    = $this->getPropertyMetadataMap($object);

            foreach ($data as $elementName => $value) {
                if (str_starts_with($elementName, '@') || str_starts_with($elementName, '#')) {
                    continue;
                }

                $hasProperty   = self::modelAccessor()->hasProperty($type, $elementName);
                $choiceMapping = !$hasProperty
                    ? $this->findChoicePropertyByKey($metaMap, $elementName, $type)
                    : null;

                // A boolean/integer/decimal element with an extension becomes its wrapper (#207).
                $extendedScalar = $this->denormalizeExtendedXmlScalar($object, $elementName, $choiceMapping, $value, $context);
                if ($extendedScalar !== null) {
                    self::modelAccessor()->writeValue($object, $extendedScalar[0], $extendedScalar[1]);
                    continue;
                }

                if ($choiceMapping !== null) {
                    [$propertyName, $phpType, $fhirType] = $choiceMapping;

                    if (self::modelAccessor()->hasProperty($type, $propertyName)) {
                        if ($this->denormalizer !== null && !$this->isBuiltinType($phpType)) {
                            $denormalizedValue = $this->denormalizer->denormalize($value, $phpType, 'xml', $context);
                        } else {
                            $this->recordMalformedScalar($object, $propertyName, $phpType, $value, 'xml');
                            $rawValue = $this->unwrapXmlValue($value, $phpType);

                            // A scalar choice variant with neither a value nor an extension, such as
                            // `<valueDecimal id="x"/>`, arrives as the decoded array, which raised
                            // "Cannot assign array to property" and aborted the document. One that
                            // carries an extension was read into its wrapper above (#207). See the
                            // twin guard in FHIRComplexTypeXmlNormalizer for why the placeholder is
                            // not null.
                            $denormalizedValue = is_array($rawValue) ? match ($phpType) {
                                'int'   => 0,
                                'float' => 0.0,
                                'bool'  => false,
                                default => '',
                            } : match ($phpType) {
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

                if (!$hasProperty) {
                    $this->handleUnknownElement($elementName, $value, UnknownInput::FORMAT_XML, $object, $context);

                    continue;
                }

                $meta     = $metaMap[$elementName] ?? null;

                if ($elementName === 'extension' || $elementName === 'modifierExtension') {
                    $items             = self::xmlExtensionItems($value, $elementName, $type);
                    $denormalizedValue = array_values($this->denormalizeExtensionArray($items, 'xml', $context));
                } elseif ($meta !== null && $meta->propertyKind === 'resource') {
                    $resourceElementName = $this->extractResourceElementName($value);
                    if ($resourceElementName !== null && $this->denormalizer !== null && is_array($value) && isset($value[$resourceElementName])) {
                        $resolvedClass = $this->typeResolver->resolveResourceType(['resourceType' => $resourceElementName]);
                        if ($resolvedClass !== null) {
                            $wrapper           = $this->sourceChildrenNamed($sourceElement, $elementName)[0] ?? null;
                            $resourceContext   = $this->withSourceElement($context, $this->wrappedResourceElement($wrapper, $resourceElementName));
                            $denormalizedValue = $this->denormalizer->denormalize($value[$resourceElementName], $resolvedClass, 'xml', $resourceContext);
                            self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                            continue;
                        }
                    }
                    $denormalizedValue = null;
                } elseif ($meta !== null && $meta->propertyKind === 'scalar' && $meta->isArray) {
                    // Repeating bool/int/decimal (`array<IntegerPrimitive|int>`): same path as
                    // FHIRComplexTypeXmlNormalizer, so item ids and extensions survive (#276).
                    $denormalizedValue = $this->denormalizeScalarArrayFromXml($object, $elementName, $meta, $value, $context);
                } elseif ($meta !== null && $meta->phpItemClass !== null && $this->denormalizer !== null) {
                    $phpItemClass = $meta->phpItemClass;
                    $items        = $this->unwrapXmlValue($value, 'array');
                    if (is_array($items) && !array_is_list($items)) {
                        $items = [$items];
                    }
                    // Present yet strips to nothing: one occurrence that was empty, not zero.
                    // See self::isEmptyXmlElement().
                    if ($items === []) {
                        $items = [''];
                    }
                    $denormalizedValue = [];
                    $sourceChildren    = $this->sourceChildrenNamed($sourceElement, $elementName);
                    foreach (array_values((array) $items) as $index => $item) {
                        /** @var class-string $phpItemClass */
                        $denormalizedValue[] = $this->denormalizer->denormalize($item, $phpItemClass, 'xml', $this->withSourceElement($context, $sourceChildren[$index] ?? null));
                    }
                } elseif ($this->denormalizer !== null) {
                    $propertyType = $this->getPropertyType($type, $elementName);
                    if ($propertyType !== null && !$this->isBuiltinType($propertyType)) {
                        $childContext      = $this->withSourceElement($context, $this->sourceChildrenNamed($sourceElement, $elementName)[0] ?? null);
                        $denormalizedValue = $this->denormalizer->denormalize($value, $propertyType, 'xml', $childContext);
                    } else {
                        $this->recordMalformedScalar($object, $elementName, $propertyType, $value, 'xml');
                        $denormalizedValue = $this->unwrapXmlValue($value, $propertyType);
                        if (is_array($denormalizedValue) && isset($denormalizedValue['@value'])) {
                            $denormalizedValue = $denormalizedValue['@value'];
                        }
                        // NOTE: a scalar int/float/bool coercion using $meta->phpItemClass formerly lived
                        // here, but it was unreachable dead code — any property with a non-null
                        // phpItemClass is intercepted by the earlier `phpItemClass !== null` branch, so
                        // $meta?->phpItemClass is always null at this point (verified: PHPStan + runtime
                        // probe across the round-trip suite). Removed. See M02b backlog note re: whether
                        // backbone scalar primitives need coercion on this XML path at all.
                    }
                } else {
                    $propertyType      = $this->getPropertyType($type, $elementName);
                    $denormalizedValue = ($propertyType !== null && !$this->isBuiltinType($propertyType))
                        ? null
                        : $this->denormalizeBasicValue($value, 'xml', $context);
                }

                self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
            }

            return $object;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $type, $e->getMessage()), 0, $e);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        if ($format !== 'xml') {
            return false;
        }

        // An empty element still claims its backbone type: refusing it here left Symfony with no
        // normalizer at all and aborted the whole document. See self::isEmptyXmlElement().
        if (!is_array($data) && !self::isEmptyXmlElement($data)) {
            return false;
        }

        static $cache = [];
        if (array_key_exists($type, $cache)) {
            return $cache[$type];
        }

        try {
            return $cache[$type] = $this->structureKinds->declaredKindOf($type) === FHIRStructureKind::BackboneElement;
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
    private function normalizeForXML(object $object, FHIRSerializationContext $fhirContext, array $context): array
    {
        $data              = [];
        $metaMap           = $this->getPropertyMetadataMap($object);
        $includeExtensions = $fhirContext->includeExtensions;

        // One read of the instance instead of a reflection lookup per declared property.
        $values = self::modelAccessor()->initializedPublicValues($object);

        foreach (self::modelAccessor()->publicPropertyNames($object) as $propertyName) {
            // Unwritten and explicitly null both read as null here, and the skip below catches both.
            $value = $values[$propertyName] ?? null;

            if ($value === null || (is_array($value) && empty($value))) {
                continue;
            }

            $meta   = $metaMap[$propertyName] ?? null;
            $xmlKey = $meta !== null ? ($meta->jsonKey ?? $propertyName) : $propertyName;

            if ($propertyName === 'extension' || $propertyName === 'modifierExtension') {
                if ($includeExtensions) {
                    $normalizedValue = $this->normalizeExtensions($value, 'xml', $context);
                    if ($normalizedValue !== null && !empty($normalizedValue)) {
                        $data[$propertyName] = $normalizedValue;
                    }
                }
                continue;
            }

            if ($meta !== null && $meta->isChoice && !empty($meta->variants)) {
                $choiceMatch = $this->resolveChoiceVariant($value, $meta->variants);
                if ($choiceMatch !== null) {
                    [, $resolvedKey]              = $choiceMatch;
                    $xmlKey                       = $resolvedKey;
                    if ($this->isPrimitiveWithExtensions($value)) {
                        $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $context, $includeExtensions);
                        if ($normalizedValue !== null) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    } elseif (is_scalar($value)) {
                        $data[$xmlKey] = $this->wrapScalarForXml($value);
                    } else {
                        $normalizedValue = $this->normalizer !== null
                            ? $this->normalizer->normalize($value, 'xml', $context)
                            : $this->normalizeBasicValue($value, 'xml', $context);
                        if ($normalizedValue !== null) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    }
                    continue;
                }
            }

            // Polymorphic resource: wrap with resource type element name
            if ($meta !== null && $meta->propertyKind === 'resource') {
                $wrapped = $this->normalizePolymorphicResourcesXml($value, $meta, $context);
                if ($wrapped !== null) {
                    $data[$xmlKey] = $wrapped;
                }
                continue;
            }

            // xmlAttr properties emit as XML attributes on the parent element
            if ($meta !== null && $meta->xmlSerializedName !== null && is_scalar($value)) {
                $data[$meta->xmlSerializedName] = is_bool($value)
                    ? ($value ? 'true' : 'false')
                    : (string) $value;
                continue;
            }

            if (is_array($value) && ($meta?->propertyKind === 'primitive' || $meta?->propertyKind === 'scalar')) {
                $normalizedValue = $this->normalizePrimitiveArrayForXml($value, $context, $includeExtensions);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            } elseif ($this->isPrimitiveWithExtensions($value)) {
                $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $context, $includeExtensions);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            } elseif (is_scalar($value)) {
                $data[$xmlKey] = $this->wrapScalarForXml($value);
            } else {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'xml', $context)
                    : $this->normalizeBasicValue($value, 'xml', $context);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            }
        }

        return $data;
    }
}
