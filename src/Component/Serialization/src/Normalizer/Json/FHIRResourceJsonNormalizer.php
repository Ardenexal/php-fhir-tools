<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json;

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
 * JSON normalizer for FHIR resource classes.
 *
 * @author Ardenexal
 */
class FHIRResourceJsonNormalizer extends AbstractFHIRNormalizer
{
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
            $debugInfo = FHIRSerializationDebugInfo::forNormalization('json', null, get_class($object), self::class, $context);
        }

        try {
            $result = $this->normalizeForJSON($object, $resourceType, $fhirContext, $context);

            if ($debugInfo !== null) {
                $context['fhir_debug_info'] = $debugInfo->completed();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof FHIRSerializationException || $e instanceof InvalidArgumentException) {
                throw $e;
            }

            throw FHIRSerializationException::formatError('json', $e->getMessage(), ['object_type' => get_class($object), 'resource_type' => $resourceType]);
        }
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if ($format === 'xml') {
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

        if (!is_array($data)) {
            throw new NotNormalizableValueException('Expected array, got ' . gettype($data));
        }

        $debugInfo = null;
        if ($fhirContext->enableDebugInfo) {
            $debugInfo = FHIRSerializationDebugInfo::forDenormalization('json', null, $type, self::class, $context);
        }

        try {
            $result = $this->denormalizeFromJSON($data, $type, $fhirContext, $context);

            if ($debugInfo !== null) {
                $context['fhir_debug_info'] = $debugInfo->completed();
            }

            return $result;
        } catch (\Throwable $e) {
            if ($e instanceof FHIRSerializationException || $e instanceof NotNormalizableValueException) {
                throw $e;
            }

            throw FHIRSerializationException::formatError('json', $e->getMessage(), ['target_type' => $type, 'data_keys' => array_keys($data)], $e);
        }
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        if ($format === 'xml') {
            return false;
        }

        if (!is_array($data)) {
            return false;
        }

        if (!isset($data['resourceType'])) {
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
    private function normalizeForJSON(object $object, string $resourceType, FHIRSerializationContext $fhirContext, array $context): array
    {
        $data                 = [];
        $data['resourceType'] = $resourceType;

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

            $meta    = $metaMap[$propertyName] ?? null;
            $jsonKey = $meta !== null ? ($meta->jsonKey ?? $propertyName) : $propertyName;

            if ($meta !== null && $meta->isChoice && !empty($meta->variants)) {
                $choiceMatch = $this->resolveChoiceVariant($value, $meta->variants);
                if ($choiceMatch !== null) {
                    [, $resolvedKey, $resolvedFhirType]              = $choiceMatch;
                    $jsonKey                                         = $resolvedKey;
                    if ($this->isPrimitiveWithExtensions($value)) {
                        $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'json', $context, $fhirContext->includeExtensions);
                        if ($normalizedValue !== null) {
                            // An extension-only primitive has no value: write only its `_` key, never `"key": null`.
                            if (array_key_exists('value', $normalizedValue)) {
                                $data[$jsonKey] = $normalizedValue['value'];
                            }
                            if (isset($normalizedValue['extensions']) && $fhirContext->includeExtensions) {
                                $data['_' . $jsonKey] = ['extension' => $normalizedValue['extensions']];
                            }
                        }
                    } else {
                        $normalizedValue = $this->normalizer !== null
                            ? $this->normalizer->normalize($value, 'json', $context)
                            : $this->normalizeBasicValue($value, 'json', $context);
                        if (($resolvedFhirType === 'decimal' || $resolvedFhirType === 'http://hl7.org/fhirpath/System.Decimal') && is_string($normalizedValue) && is_numeric($normalizedValue)) {
                            $normalizedValue = (float) $normalizedValue;
                        }
                        if ($normalizedValue !== null && !$this->shouldOmitValue($normalizedValue, $fhirContext)) {
                            $data[$jsonKey] = $normalizedValue;
                        }
                    }
                    continue;
                }
            }

            if (is_array($value)) {
                $normalizedArray = $this->normalizeArrayWithExtensions($value, $jsonKey, $fhirContext, $context);
                if ($normalizedArray !== null) {
                    $data[$jsonKey] = $normalizedArray['values'];
                    if (isset($normalizedArray['extensions']) && $fhirContext->includeExtensions) {
                        $data['_' . $jsonKey] = $normalizedArray['extensions'];
                    }
                }
            } elseif ($this->isPrimitiveWithExtensions($value)) {
                $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'json', $context, $fhirContext->includeExtensions);
                if ($normalizedValue !== null) {
                    // An extension-only primitive has no value: write only its `_` key, never `"key": null`.
                    if (array_key_exists('value', $normalizedValue)) {
                        $data[$jsonKey] = $normalizedValue['value'];
                    }
                    if (isset($normalizedValue['extensions']) && $fhirContext->includeExtensions) {
                        $data['_' . $jsonKey] = ['extension' => $normalizedValue['extensions']];
                    }
                }
            } else {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'json', $context)
                    : $this->normalizeBasicValue($value, 'json', $context);

                $normalizedValue = $this->castNumericScalarForJson($normalizedValue, $meta);

                if ($normalizedValue !== null && !$this->shouldOmitValue($normalizedValue, $fhirContext)) {
                    $data[$jsonKey] = $normalizedValue;
                }
            }
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $context
     */
    private function denormalizeFromJSON(array $data, string $type, FHIRSerializationContext $fhirContext, array $context): mixed
    {
        if (!isset($data['resourceType'])) {
            if ($fhirContext->isStrictValidation()) {
                throw FHIRSerializationException::validationError('Missing required resourceType field');
            }
            throw new NotNormalizableValueException('Missing required resourceType field');
        }

        $resourceType = $data['resourceType'];
        if (!is_string($resourceType) || empty($resourceType)) {
            throw new NotNormalizableValueException('resourceType must be a non-empty string');
        }

        $resolvedType = $this->typeResolver->resolveResourceType($data) ?? $type;

        if ($resolvedType !== $type && !is_subclass_of($resolvedType, $type)) {
            throw new NotNormalizableValueException(sprintf('Resolved type "%s" is not compatible with expected type "%s"', $resolvedType, $type));
        }

        try {
            $object                = $this->instantiateWithDefaults($resolvedType);
            $metaMap               = $this->getPropertyMetadataMap($object);
            $unknownPropertyPolicy = $fhirContext->unknownElementPolicy;

            foreach ($data as $elementName => $value) {
                // `resourceType` is the JSON type discriminator, already consumed to choose this
                // class, and no model declares it. Skipping it explicitly matters because the
                // fall-through is the unknown-property path, which records what it drops.
                //
                // XML needs no equivalent: there the type is the element name, not a child.
                if ($elementName === 'resourceType'
                    || str_starts_with($elementName, '_')
                    || str_starts_with($elementName, '@')
                ) {
                    continue;
                }

                $hasProperty   = self::modelAccessor()->hasProperty($resolvedType, $elementName);
                $choiceMapping = !$hasProperty
                    ? $this->findChoicePropertyByKey($metaMap, $elementName, $resolvedType)
                    : null;

                if ($choiceMapping !== null) {
                    [$propertyName, $phpType, $fhirType] = $choiceMapping;

                    if (self::modelAccessor()->hasProperty($resolvedType, $propertyName)) {
                        $this->assertJsonChoiceVariantShape($elementName, $phpType, $value, $resolvedType);

                        if ($this->denormalizer !== null && !$this->isBuiltinType($phpType)) {
                            $denormalizedValue = $this->denormalizer->denormalize($value, $phpType, 'json', $context);
                        } else {
                            $this->recordMalformedScalar($object, $propertyName, $phpType, $value, 'json');
                            $denormalizedValue = ($fhirType === 'decimal' || $fhirType === 'http://hl7.org/fhirpath/System.Decimal') && is_numeric($value)
                                ? self::decimalToLexicalString($value)
                                : $value;
                        }

                        self::modelAccessor()->writeValue($object, $propertyName, $denormalizedValue);
                        continue;
                    }
                }

                if ($hasProperty) {
                    $meta         = $metaMap[$elementName] ?? null;
                    $phpItemClass = $meta?->phpItemClass;
                    self::assertJsonPrimitivePropertyShape($meta, $elementName, $value, $resolvedType);

                    // is_array($value) leads each array branch so PHPStan keeps $value's array type for
                    // the later array branches (trailing is_array would narrow it to mixed~array there).
                    if (is_array($value)
                        && $meta !== null
                        && ($meta->propertyKind === 'extension' || $meta->propertyKind === 'modifierExtension')
                    ) {
                        $denormalizedValue = $this->denormalizeExtensionArray($value, 'json', $context);
                    } elseif (is_array($value)
                        && $meta !== null
                        && $meta->isArray
                        && $meta->propertyKind === 'resource'
                        && $this->denormalizer !== null
                    ) {
                        // A polymorphic resource array — `contained`. The generator cannot emit a
                        // phpItemClass for it (there is no single class to name for `Resource`), so
                        // without this branch it falls through to the generic branch, where the
                        // declared type is the builtin `array` and every item stays a raw array.
                        // The whole constraint cascade then walks past it, as it did for JSON
                        // documents for the life of the project. FHIRResourceXmlNormalizer has
                        // always resolved these; this is the JSON half of that parity.
                        //
                        // Resolve each item from its OWN resourceType through the type resolver —
                        // never by interpolating a Models\{version}\… FQCN, which resolves only
                        // base-spec classes and silently defeats profiles.
                        $denormalizer = $this->denormalizer;
                        self::assertRepeatingElementIsArray($elementName, $value, $resolvedType);
                        $denormalizedValue = [];
                        foreach ($value as $item) {
                            $itemClass = is_array($item) ? $this->typeResolver->resolveResourceType($item) : null;
                            // An unresolvable resourceType keeps the raw array rather than dropping
                            // the item: losing a contained resource silently is worse than leaving
                            // it opaque, which is exactly the behaviour that held here before.
                            $denormalizedValue[] = $itemClass !== null
                                ? $denormalizer->denormalize($item, $itemClass, 'json', $context)
                                : $item;
                        }
                    } elseif (is_array($value) && $phpItemClass !== null && $this->denormalizer !== null) {
                        // A repeating element MUST be a JSON array. Do not be lenient here: the HL7
                        // Java reference validator reports "The property reasonCode must be a JSON
                        // Array, not an Object" as an error, so silently wrapping a lone object would
                        // accept malformed FHIR that the oracle rejects.
                        //
                        // Rejecting explicitly also replaces a TypeError: iterating the object walked
                        // its *fields* into the item normalizer, where str_starts_with() received an
                        // integer key and surfaced only as an opaque "Format error (json)".
                        // Captured before the guard, which PHPStan treats as impure.
                        $denormalizer = $this->denormalizer;
                        self::assertRepeatingElementIsArray($elementName, $value, $resolvedType);
                        $denormalizedValue = [];
                        foreach ($value as $item) {
                            $denormalizedValue[] = $denormalizer->denormalize($item, $phpItemClass, 'json', $context);
                        }
                    } elseif ($this->denormalizer !== null && $meta !== null && $meta->propertyKind === 'primitive') {
                        $denormalizedValue = $this->denormalizePrimitiveProperty($meta, $resolvedType, $elementName, $value, 'json', $context, $metaMap);
                    } elseif ($this->denormalizer !== null) {
                        $propertyType = $this->getPropertyType($resolvedType, $elementName);
                        if ($propertyType !== null && !$this->isBuiltinType($propertyType)) {
                            // Captured before the cardinality guard, which PHPStan treats as impure.
                            $denormalizer = $this->denormalizer;
                            // A JSON array on a 0..1 element exceeds its maximum cardinality. Without
                            // this the array reached the complex normalizer, whose element loop assumes
                            // string keys, and str_starts_with() raised a TypeError reported only as an
                            // opaque "Format error (json)".
                            self::assertSingleValuedElement($elementName, $value, $resolvedType);
                            // A null on a complex element is malformed FHIR JSON, and without this it
                            // reached the complex normalizer, which claimed nothing and surfaced as
                            // "no supporting normalizer found" — losing the rest of the document.
                            // Complex branch only: the primitive path above relies on null placeholders.
                            self::assertComplexPropertyIsNotNull($elementName, $value, $resolvedType);
                            $denormalizedValue = $denormalizer->denormalize($value, $propertyType, 'json', $context);
                        } else {
                            $denormalizedValue = $value;
                        }
                    } else {
                        $denormalizedValue = $value;
                    }

                    self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                } else {
                    $this->handleUnknownProperty($elementName, $value, $unknownPropertyPolicy, UnknownInput::FORMAT_JSON, $object, $elementName);
                }
            }

            $this->applyPrimitiveExtensions($object, $data, $metaMap, 'json', $context);

            return $object;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $resolvedType, $e->getMessage()), 0, $e);
        }
    }
}
