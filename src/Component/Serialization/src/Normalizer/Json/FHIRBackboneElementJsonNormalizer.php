<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json;

use Ardenexal\FHIRTools\Component\Metadata\UnknownInput;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
use Ardenexal\FHIRTools\Component\Metadata\FHIRIGTypeRegistry;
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
 * JSON normalizer for FHIR backbone elements.
 *
 * @author Ardenexal
 */
class FHIRBackboneElementJsonNormalizer extends AbstractFHIRNormalizer
{
    public function __construct(
        FHIRMetadataExtractorInterface $metadataExtractor,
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

        return $this->normalizeForJSON($object, FHIRSerializationContext::fromSymfonyContext($context), $context);
    }

    public function supportsNormalization(mixed $data, ?string $format = null, array $context = []): bool
    {
        if ($format === 'xml') {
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
        if (!is_array($data)) {
            throw new NotNormalizableValueException('Expected array, got ' . gettype($data));
        }

        try {
            $object     = $this->instantiateWithConstructorDefaults($type);
            $metaMap    = $this->getPropertyMetadataMap($object);

            foreach ($data as $elementName => $value) {
                // A JSON key such as "0" is an integer in a PHP array.
                $elementName = (string) $elementName;

                if (str_starts_with($elementName, '_') || str_starts_with($elementName, '@')) {
                    continue;
                }

                $hasProperty   = self::modelAccessor()->hasProperty($type, $elementName);
                $choiceMapping = !$hasProperty
                    ? $this->findChoicePropertyByKey($metaMap, $elementName, $type)
                    : null;

                if ($choiceMapping !== null) {
                    [$propertyName, $phpType, $fhirType] = $choiceMapping;

                    if (self::modelAccessor()->hasProperty($type, $propertyName)) {
                        $this->assertJsonChoiceVariantShape($elementName, $phpType, $value, $type);

                        if ($this->denormalizer !== null && !$this->isBuiltinType($phpType)) {
                            $value             = $this->jsonWrappedIntegerScalar($object, $propertyName, $fhirType, $value);
                            $denormalizedValue = $this->denormalizer->denormalize($value, $phpType, 'json', $context);
                        } else {
                            $this->recordMalformedScalar($object, $propertyName, $phpType, $value, 'json');
                            $denormalizedValue = self::jsonChoiceScalar($value, $phpType, $fhirType);
                        }

                        self::modelAccessor()->writeValue($object, $propertyName, $denormalizedValue);
                        continue;
                    }
                }

                if ($hasProperty) {
                    self::assertJsonPropertyShape($metaMap[$elementName] ?? null, $elementName, $value, $type);

                    if ($elementName === 'extension' || $elementName === 'modifierExtension') {
                        $denormalizedValue = is_array($value)
                            ? array_values($this->denormalizeExtensionArray(array_values($value), 'json', $context))
                            : null;
                    } else {
                        $meta         = $metaMap[$elementName] ?? null;
                        $phpItemClass = $meta?->phpItemClass;

                        if ($this->denormalizer !== null) {
                            if ($phpItemClass !== null && is_array($value)) {
                                $denormalizedValue = [];
                                foreach ($value as $item) {
                                    /** @var class-string $phpItemClass */
                                    $denormalizedValue[] = $this->denormalizer->denormalize($item, $phpItemClass, 'json', $context);
                                }
                            } elseif ($meta !== null && $meta->propertyKind === 'primitive') {
                                $denormalizedValue = $this->denormalizePrimitiveProperty($meta, $type, $elementName, $value, 'json', $context, $metaMap);
                            } else {
                                $propertyType = $this->getPropertyType($type, $elementName);
                                if ($propertyType !== null && !$this->isBuiltinType($propertyType)) {
                                    $denormalizedValue = $this->denormalizer->denormalize($value, $propertyType, 'json', $context);
                                } else {
                                    $denormalizedValue = $this->jsonScalarProperty($object, $elementName, $propertyType, $value);
                                }
                            }
                        } else {
                            $propertyType      = $this->getPropertyType($type, $elementName);
                            $denormalizedValue = ($propertyType !== null && !$this->isBuiltinType($propertyType))
                                ? null
                                : $this->denormalizeBasicValue($value, 'json', $context);
                        }
                    }

                    self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                } else {
                    $this->handleUnknownElement($elementName, $value, UnknownInput::FORMAT_JSON, $object, $context);
                }
            }

            $this->applyPrimitiveExtensions($object, $data, $metaMap, 'json', $context);

            return $object;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $type, $e->getMessage()), 0, $e);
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
    private function normalizeForJSON(object $object, FHIRSerializationContext $fhirContext, array $context): array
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

            $meta    = $metaMap[$propertyName] ?? null;
            $jsonKey = $meta !== null ? ($meta->jsonKey ?? $propertyName) : $propertyName;

            if ($propertyName === 'extension' || $propertyName === 'modifierExtension') {
                if ($includeExtensions) {
                    $normalizedValue = $this->normalizeExtensions($value, 'json', $context);
                    if ($normalizedValue !== null && !empty($normalizedValue)) {
                        $data[$propertyName] = $normalizedValue;
                    }
                }
                continue;
            }

            if ($meta !== null && $meta->isChoice && !empty($meta->variants)) {
                $choiceMatch = $this->resolveChoiceVariant($value, $meta->variants);
                if ($choiceMatch !== null) {
                    [, $resolvedKey, $resolvedFhirType]              = $choiceMatch;
                    $jsonKey                                         = $resolvedKey;
                    if ($this->isPrimitiveWithExtensions($value)) {
                        $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'json', $context, $includeExtensions);
                        if ($normalizedValue !== null) {
                            // An extension-only primitive has no value: write only its `_` key, never `"key": null`.
                            if (array_key_exists('value', $normalizedValue)) {
                                $data[$jsonKey] = $normalizedValue['value'];
                            }
                            $underscore = self::jsonUnderscoreEntry($normalizedValue, $includeExtensions);
                            if ($underscore !== null) {
                                $data['_' . $jsonKey] = $underscore;
                            }
                        }
                    } else {
                        $normalizedValue = $this->normalizer !== null
                            ? $this->normalizer->normalize($value, 'json', $context)
                            : $this->normalizeBasicValue($value, 'json', $context);
                        if (($resolvedFhirType === 'decimal' || $resolvedFhirType === 'http://hl7.org/fhirpath/System.Decimal') && is_string($normalizedValue) && is_numeric($normalizedValue)) {
                            $normalizedValue = (float) $normalizedValue;
                        }
                        if ($normalizedValue !== null) {
                            $data[$jsonKey] = $normalizedValue;
                        }
                    }
                    continue;
                }
            }

            if (($meta?->propertyKind === 'primitive' || $meta?->propertyKind === 'scalar') && is_array($value)) {
                $normalizedArray = $this->normalizeArrayWithExtensions($value, $jsonKey, $fhirContext, $context, $meta);
                if ($normalizedArray !== null) {
                    $data[$jsonKey] = $normalizedArray['values'];
                    if (isset($normalizedArray['underscore'])) {
                        $data['_' . $jsonKey] = $normalizedArray['underscore'];
                    }
                }
                continue;
            }

            if ($this->isPrimitiveWithExtensions($value)) {
                $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'json', $context, $includeExtensions);
                if ($normalizedValue !== null) {
                    // An extension-only primitive has no value: write only its `_` key, never `"key": null`.
                    if (array_key_exists('value', $normalizedValue)) {
                        $data[$jsonKey] = $normalizedValue['value'];
                    }
                    $underscore = self::jsonUnderscoreEntry($normalizedValue, $includeExtensions);
                    if ($underscore !== null) {
                        $data['_' . $jsonKey] = $underscore;
                    }
                }
            } else {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'json', $context)
                    : $this->normalizeBasicValue($value, 'json', $context);

                $normalizedValue = $this->castNumericScalarForJson($normalizedValue, $meta);

                if ($normalizedValue !== null) {
                    $data[$jsonKey] = $normalizedValue;
                }
            }
        }

        return $data;
    }
}
