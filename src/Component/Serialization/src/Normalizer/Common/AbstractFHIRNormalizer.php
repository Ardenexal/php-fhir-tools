<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Common;

use Ardenexal\FHIRTools\Component\Metadata\Contract\FHIRComplexExtensionInterface;
use Ardenexal\FHIRTools\Component\Metadata\Attribute\FHIRPrimitive;
use Ardenexal\FHIRTools\Component\Metadata\Contract\FHIRExtensionInterface;
use Ardenexal\FHIRTools\Component\Metadata\Contract\FHIRTemporalValue;
use Ardenexal\FHIRTools\Component\Models\Primitive\FHIRDate;
use Ardenexal\FHIRTools\Component\Models\Primitive\FHIRDateTime;
use Ardenexal\FHIRTools\Component\Models\Primitive\FHIRInstant;
use Ardenexal\FHIRTools\Component\Models\Primitive\FHIRTime;
use Ardenexal\FHIRTools\Component\Serialization\Json\FHIRJsonEncoder;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRConformanceViolationException;
use Ardenexal\FHIRTools\Component\Serialization\Exception\FHIRSerializationException;
use Ardenexal\FHIRTools\Component\Metadata\ComplexExtensionSubExtensions;
use Ardenexal\FHIRTools\Component\Metadata\IncompleteComplexExtension;
use Ardenexal\FHIRTools\Component\Metadata\UnknownInput;
use Ardenexal\FHIRTools\Component\Metadata\MalformedPrimitive;
use Ardenexal\FHIRTools\Component\Metadata\MalformedPrimitiveRecorder;
use Ardenexal\FHIRTools\Component\Metadata\UnknownInputRecorder;
use Ardenexal\FHIRTools\Component\Metadata\FHIRIGTypeRegistry;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRMetadataExtractorInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\PropertyMetadata;
use Ardenexal\FHIRTools\Component\Metadata\Type\PropertyVariantMetadata;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Serializer\SerializerAwareInterface;
use Symfony\Component\Serializer\SerializerInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRModelAccessor;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRModelAccessorInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProvider;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProviderInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIROperationMetadataProvider;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIROperationMetadataProviderInterface;

/**
 * Abstract base class for FHIR normalizers providing shared utility methods.
 *
 * @author Ardenexal
 */
abstract class AbstractFHIRNormalizer implements FHIRNormalizerInterface, SerializerAwareInterface
{
    /**
     * Reads generated model shape so this hierarchy never holds a reflection handle itself.
     *
     * Shared and lazily built rather than injected: every subclass in this hierarchy has its own
     * constructor and not all of them chain to a parent, so a constructor-assigned property would be
     * uninitialised on some paths. The accessor is stateless apart from its caches.
     */
    private static ?FHIRModelAccessorInterface $sharedModelAccessor = null;

    /** Shared for the same reason as the accessor above: derived from class shape, so stateless. */
    private static ?FHIRStructureKindProviderInterface $sharedStructureKinds = null;

    /** Shared operation-metadata reader; stateless apart from its caches. */
    private static ?FHIROperationMetadataProviderInterface $sharedOperationMetadata = null;

    /**
     * The shared operation-metadata provider.
     *
     * @return FHIROperationMetadataProviderInterface Reader for operation attributes
     */
    protected static function operationMetadata(): FHIROperationMetadataProviderInterface
    {
        return self::$sharedOperationMetadata ??= new FHIROperationMetadataProvider();
    }

    /**
     * The shared model accessor.
     *
     * @return FHIRModelAccessorInterface Reader for generated model shape
     */
    protected static function modelAccessor(): FHIRModelAccessorInterface
    {
        return self::$sharedModelAccessor ??= new FHIRModelAccessor();
    }

    /**
     * The public properties a normalizer writes as FHIR elements.
     *
     * A typed complex extension declares one constructor property per sub-extension, and its
     * constructor also builds that sub-extension from it. Only the sub-extension is FHIR - the typed
     * property is not an element of Extension - so the properties the complex extension class itself
     * declares are left out, and the sub-extensions carry their values.
     *
     * @param object $object The model being written
     *
     * @return list<string> Property names, in declaration order
     */
    protected static function serializedPropertyNames(object $object): array
    {
        $names = self::modelAccessor()->publicPropertyNames($object);
        if (!$object instanceof FHIRComplexExtensionInterface) {
            return $names;
        }

        return array_values(array_filter(
            $names,
            static fn (string $name): bool => !is_a((string) self::modelAccessor()->owningClassOf($object, $name), FHIRComplexExtensionInterface::class, true),
        ));
    }

    /**
     * The shared structure-kind provider.
     *
     * The concrete normalizers take one by constructor injection, but methods on this base class are
     * reached from paths that never see it, so they share this one instead. Its caches are derived
     * from generated class shape, so two instances cannot disagree.
     *
     * @return FHIRStructureKindProviderInterface Reader for structural attributes
     */
    protected static function structureKinds(): FHIRStructureKindProviderInterface
    {
        return self::$sharedStructureKinds ??= new FHIRStructureKindProvider();
    }

    protected ?NormalizerInterface $normalizer = null;

    protected ?DenormalizerInterface $denormalizer = null;

    /** @var array<string, FHIRPrimitive|null> */
    private array $primitiveAttributeCache = [];

    /** @var array<class-string, array<string, array{0: string, 1: string, 2: string}>> */
    private static array $choiceKeyIndexCache = [];

    /**
     * Answers of wrappableScalarTypeOf(), by `class::property`; read on every scalar element.
     *
     * @var array<string, string|null>
     */
    private static array $wrappableScalarTypeCache = [];

    /** @var array<class-string, array<string, mixed>> */
    private static array $ctorDefaultsCache = [];

    private readonly string $baseExtensionClass;

    private readonly string $fhirVersion;

    public function __construct(
        protected readonly FHIRMetadataExtractorInterface $metadataExtractor,
        ?NormalizerInterface $normalizer = null,
        ?DenormalizerInterface $denormalizer = null,
        string $fhirVersion = 'R4',
        protected ?FHIRIGTypeRegistry $igTypeRegistry = null,
    ) {
        $this->normalizer         = $normalizer;
        $this->denormalizer       = $denormalizer;
        $this->fhirVersion        = $fhirVersion;
        $this->baseExtensionClass = FhirVersion::from($fhirVersion)->extensionFqcn();
    }

    public function setSerializer(SerializerInterface $serializer): void
    {
        if ($serializer instanceof NormalizerInterface) {
            $this->normalizer = $serializer;
        }

        if ($serializer instanceof DenormalizerInterface) {
            $this->denormalizer = $serializer;
        }
    }

    // -------------------------------------------------------------------------
    // Primitive detection
    // -------------------------------------------------------------------------

    protected function isPrimitiveWithExtensions(mixed $value): bool
    {
        if (!is_object($value)) {
            return false;
        }

        return $this->metadataExtractor->isPrimitiveType($value);
    }

    /**
     * Walk the class hierarchy and return the first FHIRPrimitive attribute found, or null.
     */
    protected function findFHIRPrimitiveAttribute(string $type): ?FHIRPrimitive
    {
        if (array_key_exists($type, $this->primitiveAttributeCache)) {
            return $this->primitiveAttributeCache[$type];
        }

        // An unloadable name answers null here rather than throwing, which is what the caught
        // ReflectionException produced when this walked the chain itself.
        return $this->primitiveAttributeCache[$type] = self::structureKinds()->nearestPrimitiveAttribute($type);
    }

    protected function hasFHIRPrimitiveAttribute(string $type): bool
    {
        return $this->findFHIRPrimitiveAttribute($type) !== null;
    }

    // -------------------------------------------------------------------------
    // Normalization helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null
     */
    protected function normalizePrimitiveWithExtensions(mixed $value, ?string $format, array $context, bool $includeExtensions = true): ?array
    {
        if (!is_object($value)) {
            return null;
        }

        $result = [];
        $raw    = self::modelAccessor()->readInitializedValue($value, 'value');
        $id     = self::modelAccessor()->readInitializedValue($value, 'id');

        // Each conversion below tests its own input, so running them on a null read is a no-op and
        // the guarded read needs no initialisation branch of its own.
        if ($raw instanceof FHIRTemporalValue) {
            $raw = (string) $raw;
        }

        // XmlEncoder casts PHP booleans to int; FHIR XML requires "true"/"false".
        if (is_bool($raw) && $format === 'xml') {
            $raw = $raw ? 'true' : 'false';
        }

        if (is_string($raw) && is_numeric($raw) && $format !== 'xml') {
            if ($this->isDecimalPrimitive($value)) {
                $raw = (float) $raw;
            }
        }

        // An id-only element is kept, but not when stripping its extensions leaves it with no value:
        // an `id` alone would break ele-1 ("must have a @value or children").
        if (is_string($id) && ($raw !== null || $includeExtensions)) {
            $result[($format === 'xml') ? '@id' : 'id'] = $id;
        }

        if ($raw !== null) {
            $valueKey          = ($format === 'xml') ? '@value' : 'value';
            $result[$valueKey] = $raw;
        }

        if ($includeExtensions) {
            // A class with no `extension` property and one whose slot is unwritten both read as null,
            // which is the same skip the absent-property branch used to make separately.
            $extensions = self::modelAccessor()->readInitializedValue($value, 'extension');

            if ($extensions !== null && !empty($extensions)) {
                if ($this->normalizer !== null) {
                    $normalizedExtensions = $this->normalizer->normalize($extensions, $format, $context);
                } else {
                    $normalizedExtensions = $extensions;
                }
                $extensionKey          = ($format === 'xml') ? 'extension' : 'extensions';
                $result[$extensionKey] = $normalizedExtensions;
            }
        }

        return empty($result) ? null : $result;
    }

    /**
     * Build the JSON `_x` object for a primitive from its normalizePrimitiveWithExtensions() result.
     *
     * The object carries the primitive's `id` and its extensions. Extensions are left out when
     * `$includeExtensions` is false; the `id` is not an extension, so it stays whenever the result has one.
     *
     * @param array<string, mixed> $normalized
     *
     * @return array<string, mixed>|null null when the primitive has neither
     */
    protected static function jsonUnderscoreEntry(array $normalized, bool $includeExtensions): ?array
    {
        $entry = [];

        if (isset($normalized['id'])) {
            $entry['id'] = $normalized['id'];
        }

        if ($includeExtensions && isset($normalized['extensions'])) {
            $entry['extension'] = $normalized['extensions'];
        }

        return $entry === [] ? null : $entry;
    }

    /**
     * Normalize each extension object in the array via the injected normalizer.
     *
     * @param array<string, mixed> $context
     *
     * @return list<mixed>|null
     */
    protected function normalizeExtensions(mixed $extensions, ?string $format, array $context): ?array
    {
        if (!is_array($extensions) || empty($extensions)) {
            return null;
        }

        $result = [];
        foreach ($extensions as $extension) {
            $normalizedExtension = $this->normalizer !== null
                ? $this->normalizer->normalize($extension, $format, $context)
                : $this->normalizeBasicValue($extension, $format, $context);

            if ($normalizedExtension !== null) {
                $result[] = $normalizedExtension;
            }
        }

        return count($result) === 0 ? null : $result;
    }

    /**
     * Serialize an array of primitives into parallel FHIR JSON arrays.
     *
     * Returns ['values' => [...], 'underscore' => [...]] where 'underscore' is the parallel `_x`
     * array, present only when at least one item carries an `id` or an extension.
     *
     * A native scalar item of a repeating boolean/integer/decimal (`$meta` kind `scalar`) is written
     * as a JSON number, as the single-valued element is.
     *
     * @param array<mixed>         $array
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>|null
     */
    protected function normalizeArrayWithExtensions(array $array, string $propertyName, FHIRSerializationContext $fhirContext, array $context, ?PropertyMetadata $meta = null): ?array
    {
        if (empty($array)) {
            return null;
        }

        $normalizedValues = [];
        $underscore       = [];
        $hasUnderscore    = false;

        foreach ($array as $index => $item) {
            if ($this->shouldOmitValue($item, $fhirContext)) {
                continue;
            }

            if (is_object($item) && $this->metadataExtractor->isPrimitiveType($item)) {
                $primitiveResult = $this->normalizePrimitiveWithExtensions($item, 'json', $context, $fhirContext->includeExtensions);
                if ($primitiveResult !== null) {
                    // An extension-only occurrence has no value key; FHIR JSON writes null in its slot.
                    $normalizedValues[$index] = $primitiveResult['value'] ?? null;
                    $underscore[$index]       = self::jsonUnderscoreEntry($primitiveResult, $fhirContext->includeExtensions);
                    $hasUnderscore            = $hasUnderscore || $underscore[$index] !== null;
                }
            } else {
                if (is_array($item)) {
                    $normalizedItem = $item;
                } elseif ($this->normalizer !== null) {
                    $normalizedItem = $this->normalizer->normalize($item, 'json', $context);
                } else {
                    $normalizedItem = $this->normalizeBasicValue($item, 'json', $context);
                }

                if ($normalizedItem !== null && !$this->shouldOmitValue($normalizedItem, $fhirContext)) {
                    $normalizedValues[$index] = $this->castNumericScalarForJson($normalizedItem, $meta);
                    $underscore[$index]       = null;
                }
            }
        }

        if (empty($normalizedValues)) {
            return null;
        }

        $result = ['values' => array_values($normalizedValues)];

        if ($hasUnderscore) {
            $sparseUnderscore = [];
            $valueIndices     = array_keys($normalizedValues);
            foreach ($valueIndices as $originalIndex => $valueIndex) {
                $sparseUnderscore[$originalIndex] = $underscore[$valueIndex] ?? null;
            }
            $result['underscore'] = array_values($sparseUnderscore);
        }

        return $result;
    }

    /**
     * Wrap a polymorphic resource property for XML output.
     *
     * FHIR XML requires polymorphic resource properties to be wrapped with the
     * resource type as the element name, e.g. <contained><Medication>...</Medication></contained>.
     *
     * @param array<string, mixed> $context
     *
     * @return array<mixed>|null
     */
    protected function normalizePolymorphicResourcesXml(mixed $value, PropertyMetadata $meta, array $context): mixed
    {
        if ($meta->isArray && is_array($value)) {
            $wrappedItems = [];
            foreach ($value as $item) {
                if (!is_object($item)) {
                    continue;
                }
                $itemResourceType = $this->metadataExtractor->extractResourceType($item);
                if ($itemResourceType === null) {
                    continue;
                }
                $normalizedItem = $this->normalizer !== null
                    ? $this->normalizer->normalize($item, 'xml', $context)
                    : $this->normalizeBasicValue($item, 'xml', $context);
                if ($normalizedItem !== null) {
                    $wrappedItems[] = [$itemResourceType => $normalizedItem];
                }
            }

            return !empty($wrappedItems) ? $wrappedItems : null;
        }

        if (!$meta->isArray && is_object($value)) {
            $itemResourceType = $this->metadataExtractor->extractResourceType($value);
            if ($itemResourceType !== null) {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'xml', $context)
                    : $this->normalizeBasicValue($value, 'xml', $context);
                if ($normalizedValue !== null) {
                    return [$itemResourceType => $normalizedValue];
                }
            }
        }

        return null;
    }

    /**
     * Wrap a scalar value as an XML element with a @value attribute.
     *
     * XmlEncoder emits ['@value' => 'x'] as <element value="x"/>.
     *
     * @return array<string, mixed>
     */
    protected function wrapScalarForXml(mixed $value): array
    {
        return ['@value' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value];
    }

    /**
     * @param array<string, mixed> $context
     */
    protected function normalizeBasicValue(mixed $value, ?string $format, array $context): mixed
    {
        if (is_scalar($value) || is_null($value)) {
            return $value;
        }

        if (is_array($value)) {
            $result = [];
            foreach ($value as $key => $item) {
                $normalizedItem = $this->normalizeBasicValue($item, $format, $context);
                if ($normalizedItem !== null) {
                    $result[$key] = $normalizedItem;
                }
            }

            return $result;
        }

        if (is_object($value)) {
            $result   = [];
            $accessor = self::modelAccessor();

            foreach ($accessor->initializedPublicValues($value) as $propertyName => $propertyValue) {
                if ($propertyValue !== null) {
                    $result[$propertyName] = $this->normalizeBasicValue($propertyValue, $format, $context);
                }
            }

            return $result;
        }

        return $value;
    }

    // -------------------------------------------------------------------------
    // Denormalization helpers
    // -------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $context
     */
    protected function denormalizeBasicValue(mixed $value, ?string $format, array $context): mixed
    {
        return $value;
    }

    /**
     * @param object|string                   $owner        An instance or class name owning the property
     * @param string                          $propertyName Property being filled
     * @param array<string, PropertyMetadata> $metaMap
     * @param array<string, mixed>            $context
     */
    protected function denormalizePrimitiveProperty(
        PropertyMetadata $meta,
        object|string $owner,
        string $propertyName,
        mixed $value,
        ?string $format,
        array $context,
        array $metaMap,
    ): mixed {
        if ($this->denormalizer === null) {
            return $value;
        }

        if ($meta->isArray && is_array($value)) {
            $primitiveClass = $meta->phpItemClass ?? $this->resolvePrimitiveArrayItemClass($owner, $meta->fhirType, $metaMap);
            if ($primitiveClass === null) {
                return $value;
            }

            // One occurrence of a repeating element is not a list. `XmlEncoder` decodes
            // `<profile value="X"/>` to the element's own map, `['@value' => 'X', '#' => '']`, and
            // only decodes two or more occurrences to a list of such maps. Iterating the
            // single-occurrence map walks its *keys*, so `Meta.profile` came back holding two
            // primitives from one element: 'X' from `@value`, then '' from `#`. Two occurrences in
            // yielded two out, which is why this read as correct for so long.
            //
            // Wrapping is what every sibling branch in FHIRComplexTypeXmlNormalizer already does
            // (search: `!array_is_list`); this one was the omission. It also restores the child
            // extension of a lone occurrence, which the key walk dropped along with the count.
            //
            // JSON is unaffected: a repeating primitive is always a JSON array, so it is always a
            // list here and takes the same path it did before.
            $items = array_is_list($value) ? $value : [$value];

            $result = [];
            foreach ($items as $item) {
                $result[] = $this->denormalizer->denormalize($item, $primitiveClass, $format, $context);
            }

            return $result;
        }

        if (!$meta->isArray) {
            $primitiveClass = $this->getFirstNonBuiltinTypeFromProperty($owner, $propertyName);
            if ($primitiveClass === null) {
                // XML encodes primitive values as attributes: <lang value="x"/> → ['@value' => 'x'].
                // Builtin PHP types can't hold extensions, so extract the scalar or return null.
                if (is_array($value) && isset($value['@value'])) {
                    return $value['@value'];
                }

                return is_array($value) ? null : $value;
            }

            return $this->denormalizer->denormalize($value, $primitiveClass, $format, $context);
        }

        return $value;
    }

    /**
     * Second-pass: attach each JSON `_x` object's `id` and extensions to the primitive property it names.
     *
     * @param array<string, mixed>            $data
     * @param array<string, PropertyMetadata> $metaMap
     * @param array<string, mixed>            $context
     */
    protected function applyPrimitiveExtensions(
        object $object,
        array $data,
        array $metaMap,
        ?string $format,
        array $context,
    ): void {
        $accessor = self::modelAccessor();

        foreach ($data as $elementName => $extData) {
            $elementName = (string) $elementName;

            if (!str_starts_with($elementName, '_')) {
                continue;
            }

            $baseName = substr($elementName, 1);
            $meta     = $metaMap[$baseName] ?? null;

            if ($meta === null) {
                // `_valueString` names a choice variant, not a property, so the map has no entry for it.
                $this->applyChoicePrimitiveExtension($object, $baseName, $extData, $metaMap, $format, $context);

                continue;
            }

            // A boolean/integer/decimal element is a native scalar that also admits its primitive
            // wrapper (#207); it reaches this pass as `scalar`. A repeating one, such as
            // `TestScript.metadata.capability.origin`, is `array<IntegerPrimitive|int>`.
            $isWrappableScalar = $meta->propertyKind === 'scalar';

            if (($meta->propertyKind !== 'primitive' && !$isWrappableScalar) || !$accessor->hasProperty($object, $baseName)) {
                continue;
            }

            if (!$meta->isArray) {
                if (!self::carriesPrimitiveElementData($extData)) {
                    continue;
                }

                $current = $accessor->readInitializedValue($object, $baseName);

                if (!is_object($current)) {
                    $primitiveClass = $this->getFirstNonBuiltinTypeFromProperty($object, $baseName);
                    if ($primitiveClass === null || $this->denormalizer === null) {
                        continue;
                    }

                    $rawValue = is_scalar($current) ? $current : null;
                    $current  = $this->denormalizer->denormalize($rawValue, $primitiveClass, $format, $context);
                    $accessor->writeValue($object, $baseName, $current);
                }

                $this->writePrimitiveElementData($current, $extData, $format, $context);
            } else {
                if (!is_array($extData)) {
                    continue;
                }

                // Not a plain guarded read: an unwritten slot must continue as an empty array while
                // an initialised null must fall through to the is_array skip below, and one null
                // answer cannot express both.
                $currentArray = $accessor->isPropertyInitialized($object, $baseName)
                    ? $accessor->readInitializedValue($object, $baseName)
                    : [];

                if (!is_array($currentArray)) {
                    continue;
                }

                $maxLen = max(count($currentArray), count($extData));

                for ($i = 0; $i < $maxLen; ++$i) {
                    $extEntry       = $extData[$i] ?? null;
                    $hasElementData = self::carriesPrimitiveElementData($extEntry);

                    if (!isset($currentArray[$i]) || !is_object($currentArray[$i])) {
                        if (!$hasElementData) {
                            continue;
                        }

                        $primitiveClass = $meta->phpItemClass
                            ?? $this->resolvePrimitiveArrayItemClass($object, $meta->fhirType, $metaMap)
                            ?? $this->corePrimitiveClass($meta->fhirType);
                        if ($primitiveClass === null || $this->denormalizer === null) {
                            continue;
                        }

                        // A repeating boolean/integer/decimal item is still a native scalar here; it is
                        // wrapped with its value.
                        $rawItem = isset($currentArray[$i]) && is_scalar($currentArray[$i]) ? $currentArray[$i] : null;
                        $wrapped = $isWrappableScalar
                            ? $this->wrapScalarLeniently($object, $baseName, $primitiveClass, $rawItem, $format ?? 'json', $context)
                            : $this->denormalizer->denormalize($rawItem, $primitiveClass, $format, $context);

                        if (!is_object($wrapped)) {
                            continue;
                        }

                        $currentArray[$i] = $wrapped;
                    }

                    if (!$accessor->hasProperty($currentArray[$i], 'extension')) {
                        continue;
                    }

                    if ($hasElementData) {
                        $this->writePrimitiveElementData($currentArray[$i], $extEntry, $format, $context);
                    }

                    if (!$accessor->isPropertyInitialized($currentArray[$i], 'extension')) {
                        // Only an unwritten slot gets the default; an explicit null is left alone.
                        $accessor->writeValue($currentArray[$i], 'extension', []);
                    }
                }

                $accessor->writeValue($object, $baseName, $currentArray);
            }
        }

        $this->handleUnknownPrimitiveData($object, $data, $metaMap, $context);
    }

    /**
     * Handle the parts of a document's `_x` keys that {@see self::applyPrimitiveExtensions()} has no use for.
     *
     * JSON puts a primitive's `id` and `extension` under `_x`. A key such as `_brithDate` or `_name`
     * names no primitive, and anything else inside the object, as in `"_birthDate": {"bogus": 1}`, has
     * no property on the primitive. Runs last, so that the primitives to record on exist. One that is
     * still a bare boolean or number cannot carry a record, and its owner does instead.
     *
     * @param array<string, mixed>            $data
     * @param array<string, PropertyMetadata> $metaMap
     * @param array<string, mixed>            $context
     */
    private function handleUnknownPrimitiveData(object $object, array $data, array $metaMap, array $context): void
    {
        foreach ($data as $elementName => $elementData) {
            $elementName = (string) $elementName;

            if (!str_starts_with($elementName, '_')) {
                continue;
            }

            $baseName = substr($elementName, 1);
            $meta     = $metaMap[$baseName] ?? null;
            $choice   = $meta === null ? $this->findChoicePropertyByKey($metaMap, $baseName, $object::class) : null;

            if ($meta !== null ? !in_array($meta->propertyKind, ['primitive', 'scalar'], true) : $choice === null) {
                $this->handleUnknownElement($elementName, $elementData, UnknownInput::FORMAT_JSON, $object, $context);

                continue;
            }

            if (!is_array($elementData)) {
                continue;
            }

            $primitive = self::modelAccessor()->readInitializedValue($object, $choice[0] ?? $baseName);
            $isArray   = $meta !== null && $meta->isArray;

            foreach ($isArray ? $elementData : [$elementData] as $index => $item) {
                if (!is_array($item) || array_is_list($item)) {
                    continue;
                }

                $target = is_array($primitive) ? ($primitive[$index] ?? null) : $primitive;

                foreach (array_diff_key($item, ['id' => true, 'extension' => true, FHIRJsonEncoder::OBJECT_MARKER => true]) as $name => $value) {
                    $this->handleUnknownElement((string) $name, $value, UnknownInput::FORMAT_JSON, is_object($target) ? $target : $object, $context);
                }
            }
        }
    }

    /**
     * Attach a JSON `_<choiceKey>` object's `id` and extensions (e.g. `_valueString`) to the choice property it names.
     *
     * The variant's value, if any, was written by the first pass; without one, its primitive class
     * is built here from null. Nothing is attached when the
     * variant is a builtin PHP type (which cannot hold an extension), or when the property already
     * holds a different variant, since one choice element carries exactly one type.
     *
     * @param array<string, PropertyMetadata> $metaMap
     * @param array<string, mixed>            $context
     */
    private function applyChoicePrimitiveExtension(
        object $object,
        string $choiceKey,
        mixed $extData,
        array $metaMap,
        ?string $format,
        array $context,
    ): void {
        if (!self::carriesPrimitiveElementData($extData)) {
            return;
        }

        $choiceMapping = $this->findChoicePropertyByKey($metaMap, $choiceKey, $object::class);
        if ($choiceMapping === null || $this->denormalizer === null) {
            return;
        }

        [$propertyName, $phpType, $fhirType] = $choiceMapping;
        $accessor                            = self::modelAccessor();

        if (!$accessor->hasProperty($object, $propertyName)) {
            return;
        }

        // A boolean/integer/decimal variant is a builtin; its wrapper is the class in the property's
        // union that declares the same FHIR primitive type (#207).
        $wrapperClass = $this->isBuiltinType($phpType)
            ? $this->primitiveWrapperInUnion($object, $propertyName, $fhirType)
            : $phpType;

        if ($wrapperClass === null || !class_exists($wrapperClass)) {
            return;
        }

        $current = $accessor->readInitializedValue($object, $propertyName);

        if ($current === null || ($this->isBuiltinType($phpType) && is_scalar($current))) {
            $current = $this->denormalizer->denormalize($current, $wrapperClass, $format, $context);
            $accessor->writeValue($object, $propertyName, $current);
        }

        if (!$current instanceof $wrapperClass) {
            return;
        }

        $this->writePrimitiveElementData($current, $extData, $format, $context);
    }

    /**
     * Whether a JSON `_x` object carries element data for its primitive: an `id`, an `extension`,
     * or both. An object with only an `id` is still a whole element (#276).
     *
     * An `extension` of any shape counts, `null` included, so that {@see self::writePrimitiveElementData()}
     * sees a malformed one and refuses it instead of it being skipped here (#279).
     *
     * @phpstan-assert-if-true array<mixed> $extData
     */
    private static function carriesPrimitiveElementData(mixed $extData): bool
    {
        if (!is_array($extData)) {
            return false;
        }

        return array_key_exists('extension', $extData) || isset($extData['id']);
    }

    /**
     * Copy a JSON `_x` object's `id` and extensions onto the primitive wrapper it describes.
     *
     * @param array<mixed>         $extData
     * @param array<string, mixed> $context
     *
     * @throws FHIRSerializationException when `id` is an object or array, or `extension` is not an array of objects
     */
    private function writePrimitiveElementData(object $primitive, array $extData, ?string $format, array $context): void
    {
        // A class with no `id` or `extension` property is skipped by writeValue itself.
        $accessor  = self::modelAccessor();
        $ownerType = $this->findFHIRPrimitiveAttribute($primitive::class)->primitiveType ?? $primitive::class;

        if (isset($extData['id'])) {
            // Read as an element's `id` is everywhere else: a number or boolean is cast to text, and
            // an object or array is refused.
            self::assertPrimitiveIsSimpleValue('id', $extData['id'], $ownerType);

            if (is_scalar($extData['id'])) {
                $accessor->writeValue($primitive, 'id', (string) $extData['id']);
            }
        }

        if (array_key_exists('extension', $extData)) {
            self::assertExtensionListShape($extData['extension'], $ownerType);
            $accessor->writeValue($primitive, 'extension', $this->denormalizeExtensionArray($extData['extension'], $format, $context));
        }
    }

    /**
     * Read an XML boolean/integer/decimal element that carries an extension or an `id` into its wrapper.
     *
     * Such an element is a native scalar unless it carries one (#207, #276), so the scalar
     * branches of the XML normalizers would drop them. Call this ahead of those branches.
     *
     * @param array{0: string, 1: string, 2: string}|null $choiceMapping [propertyName, phpType, fhirType] when
     *                                                                   `$elementName` is a choice variant
     * @param array<string, mixed>                        $context
     *
     * @return array{0: string, 1: object}|null [property to write, wrapper], or null when not applicable
     */
    protected function denormalizeExtendedXmlScalar(
        object $object,
        string $elementName,
        ?array $choiceMapping,
        mixed $value,
        array $context,
    ): ?array {
        // Captured before the impure calls below, which PHPStan treats as resetting it to nullable.
        $denormalizer = $this->denormalizer;

        if ($denormalizer === null || !is_array($value)
                                   || (!isset($value['extension']) && !(isset($value['@id']) && is_string($value['@id'])))
        ) {
            return null;
        }

        if ($choiceMapping !== null) {
            [$propertyName, $scalarType, $fhirType] = $choiceMapping;
            $wrapper                                = $this->isBuiltinType($scalarType)
                ? $this->primitiveWrapperInUnion($object, $propertyName, $fhirType)
                : null;
        } else {
            $propertyName = $elementName;
            $scalarType   = self::modelAccessor()->hasProperty($object, $propertyName)
                ? $this->wrappableScalarTypeOf($object, $propertyName)
                : null;
            $wrapper = $scalarType !== null ? self::modelAccessor()->declaredClassOf($object, $propertyName) : null;
        }

        if ($wrapper === null) {
            return null;
        }

        // The scalar branch this replaces recorded a malformed lexeme (`value="TRUE"`) for validation.
        $wrapped = $this->wrapScalarLeniently($object, $propertyName, $wrapper, $value, 'xml', $context);

        return $wrapped === null ? null : [$propertyName, $wrapped];
    }

    /**
     * The class in a property's declared union whose `#[FHIRPrimitive]` names the given FHIR type.
     */
    private function primitiveWrapperInUnion(object $object, string $propertyName, string $fhirType): ?string
    {
        if (!self::modelAccessor()->hasProperty($object, $propertyName)) {
            return null;
        }

        $type    = (new \ReflectionProperty($object, $propertyName))->getType();
        $members = $type instanceof \ReflectionUnionType ? $type->getTypes() : [$type];

        foreach ($members as $member) {
            if ($member instanceof \ReflectionNamedType && !$member->isBuiltin()
                                                        && $this->findFHIRPrimitiveAttribute($member->getName())?->primitiveType === $fhirType
            ) {
                return $member->getName();
            }
        }

        return null;
    }

    /**
     * Context flag: the object being read fills one entry of an `extension` list.
     *
     * Such a slot holds any `Extension`, so a typed complex extension that cannot be built may be
     * read there as plain `Extension` instead. The declared type cannot say this on its own, because
     * the list resolves each entry to its typed class before denormalizing it. Each denormalize()
     * consumes the flag, so it never reaches the element's children.
     */
    protected const EXTENSION_LIST_ENTRY_CONTEXT_KEY = '__fhir_extension_list_entry';

    /**
     * Denormalize an extension array, using the IG registry for typed extension resolution.
     *
     * @param array<mixed>         $extensionData
     * @param array<string, mixed> $context
     *
     * @return array<FHIRExtensionInterface>
     */
    protected function denormalizeExtensionArray(array $extensionData, ?string $format, array $context): array
    {
        if ($this->denormalizer === null) {
            return $extensionData;
        }

        $denormalizedExtensions = [];

        foreach ($extensionData as $extension) {
            if (!is_array($extension)) {
                $denormalizedExtensions[] = $extension;
                continue;
            }

            $targetClass = $this->baseExtensionClass;
            // XmlEncoder decodes XML attributes with an '@' prefix, so 'url' becomes '@url'.
            // Check both so JSON and XML resolve typed extensions consistently.
            $url = $extension['url'] ?? $extension['@url'] ?? null;
            if ($this->igTypeRegistry !== null && is_string($url)) {
                $targetClass = $this->igTypeRegistry->resolveExtensionClass($url, $this->fhirVersion) ?? $this->baseExtensionClass;
            }

            $denormalizedExtensions[] = $this->denormalizer->denormalize($extension, $targetClass, $format, [...$context, self::EXTENSION_LIST_ENTRY_CONTEXT_KEY => true]);
        }

        return $denormalizedExtensions;
    }

    /**
     * Handle input on a data type or backbone element that its class has no property for.
     *
     * A `value[x]` that plain Extension has and a typed extension class does not is left alone: FHIR
     * defines the property, and the extension's own definition is what rules the type out.
     *
     * @param array<string, mixed> $context
     */
    protected function handleUnknownElement(string $elementName, mixed $value, string $format, object $object, array $context): void
    {
        if ($object instanceof FHIRExtensionInterface && $this->isExtensionValueKey(ltrim($elementName, '_'))) {
            return;
        }

        // "Preserve" writes to a PHP property of the same name, and only a primitive's `value` has one
        // here. It holds the element's own value, not a child's.
        $policy = FHIRSerializationContext::fromSymfonyContext($context)->unknownElementPolicy;
        $policy = $policy === FHIRSerializationContext::UNKNOWN_POLICY_ERROR ? $policy : FHIRSerializationContext::UNKNOWN_POLICY_IGNORE;

        $this->handleUnknownProperty($elementName, $value, $policy, $format, $object, $elementName);
    }

    /**
     * Handle what a typed complex extension was built without.
     *
     * Such an extension is built from its sub-extensions alone, so nothing else reads the element.
     *
     * @param array<string, mixed> $data    the decoded extension element
     * @param array<string, mixed> $context
     */
    protected function handleUnknownBesideSubExtensions(array $data, string $format, object $built, array $context): void
    {
        foreach (array_diff_key($data, ['url' => true, 'id' => true, 'extension' => true]) as $elementName => $value) {
            $elementName = (string) $elementName;

            if (!in_array($elementName[0] ?? '', ['@', '#', '_'], true)) {
                $this->handleUnknownElement($elementName, $value, $format, $built, $context);
            }
        }
    }

    /**
     * Is this one of the `value[x]` keys plain Extension has in this FHIR version?
     */
    private function isExtensionValueKey(string $elementName): bool
    {
        if (!str_starts_with($elementName, 'value')) {
            return false;
        }

        $metaMap = $this->getPropertyMetadataMap($this->instantiateWithDefaults($this->baseExtensionClass));

        return $this->findChoicePropertyByKey($metaMap, $elementName, $this->baseExtensionClass) !== null;
    }

    /**
     * Handle unknown properties according to the configured policy.
     *
     * The record is written whatever the policy says, because recording is not a behaviour: it
     * neither places the value nor rejects the document, so every existing policy reads as it did
     * before. Only validation decides whether a record becomes a finding.
     *
     * @param string $propertyName the element or property name as the document spelled it
     * @param mixed  $value        the value that could not be placed
     * @param string $policy       one of FHIRSerializationContext::UNKNOWN_POLICY_*
     * @param string $format       UnknownInput::FORMAT_JSON or FORMAT_XML, which decides the wording
     * @param object $object       the model object being read into, and the record's key
     * @param string $elementPath  path for the error message, when the policy throws
     */
    protected function handleUnknownProperty(string $propertyName, mixed $value, string $policy, string $format, object $object, ?string $elementPath = null): void
    {
        UnknownInputRecorder::record($object, new UnknownInput($propertyName, $format));

        switch ($policy) {
            case FHIRSerializationContext::UNKNOWN_POLICY_ERROR:
                throw FHIRSerializationException::unknownElementError($propertyName, $policy, $elementPath, ['property_value' => $value]);

            case FHIRSerializationContext::UNKNOWN_POLICY_PRESERVE:
                if (property_exists($object, $propertyName)) {
                    $object->{$propertyName} = $value;
                }
                break;

            case FHIRSerializationContext::UNKNOWN_POLICY_IGNORE:
            default:
                break;
        }
    }

    /**
     * Record `boolean` and `integer` text that the property's PHP type cannot hold as written.
     *
     * Those FHIR types are generated as bare `bool` and `int`, so coercion loses the text before
     * validation could see it: `TRUE` and `yes` both become a boolean, and an out-of-range integer
     * saturates. This changes nothing about the coerced value; it only keeps the original text in
     * {@see MalformedPrimitiveRecorder}, where validation reports it.
     *
     * XML arrives as the decoded element: the bare `value` text, or an array carrying `@value`
     * alongside children. An array with neither `@value` nor `extension` is an element with nothing
     * in it, like `<valueInteger><value value="0"/></valueInteger>` in `R4.Observation-ex-pain.xml`.
     *
     * JSON types its own scalars, so the JSON type is judged first. A `boolean` written as something
     * other than `true` or `false` is recorded, such as `"valueBoolean": 1` in `R5.group-choice-bad3`.
     * An `integer` written as a string or boolean is recorded as not a JSON number, which is how the
     * reference validator reports a quoted number (`"valueDecimal": "1.2"` in `R4.cs-order-prop-r4`).
     *
     * The integer's text is then judged by the same rule as XML text: `"abc"`, `true`, `1.5` and
     * `2147483648` are recorded as malformed integers, and `"5"` is not. A JSON number's text is its
     * re-encoding, because `json_decode()` has already turned `1e2` into `100.0`; a float keeps its
     * fraction there, so it never passes as an integer.
     *
     * @param object      $object       the model object being read into, and the record's key
     * @param string      $propertyName the model property the value is written to
     * @param string|null $phpType      the property's PHP type; anything but `bool` or `int` is ignored
     * @param mixed       $rawValue     the decoded value before any coercion
     * @param string      $format       'json' or 'xml'
     */
    protected function recordMalformedScalar(object $object, string $propertyName, ?string $phpType, mixed $rawValue, string $format): void
    {
        if ($phpType !== 'bool' && $phpType !== 'int') {
            return;
        }

        if ($format === 'json') {
            if ($rawValue === null) {
                return;
            }

            if ($phpType === 'bool') {
                if (!is_bool($rawValue)) {
                    MalformedPrimitiveRecorder::record(
                        $object,
                        new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_BOOLEAN, (string) json_encode($rawValue)),
                    );
                }

                return;
            }

            if (is_string($rawValue) || is_bool($rawValue)) {
                MalformedPrimitiveRecorder::record(
                    $object,
                    new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_NOT_JSON_NUMBER, (string) json_encode($rawValue)),
                );
            }

            // The reference validator quotes a JSON string's content in its message, not the string. A
            // float keeps its fraction, so `1.0` is judged as `1.0` and not passed as `1`.
            $lexeme = is_string($rawValue) ? $rawValue : (string) json_encode($rawValue, JSON_PRESERVE_ZERO_FRACTION);

            if (!self::isIntegerLexeme($lexeme)) {
                MalformedPrimitiveRecorder::record($object, new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_INTEGER, $lexeme));
            }

            return;
        }

        // A bare `<valueInteger/>` decodes to an empty string, not an array: an element with nothing
        // in it. An explicit `value=""` arrives as `['@value' => '']` and is judged as text below.
        if ($rawValue === '') {
            MalformedPrimitiveRecorder::record($object, new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_NO_VALUE, null));

            return;
        }

        $lexeme = $rawValue;

        if (is_array($rawValue)) {
            if (!array_key_exists('@value', $rawValue)) {
                if (!array_key_exists('extension', $rawValue)) {
                    MalformedPrimitiveRecorder::record($object, new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_NO_VALUE, null));
                }

                return;
            }

            $lexeme = $rawValue['@value'];
        }

        if (!is_string($lexeme)) {
            return;
        }

        if ($phpType === 'bool') {
            if ($lexeme !== 'true' && $lexeme !== 'false') {
                MalformedPrimitiveRecorder::record($object, new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_BOOLEAN, $lexeme));
            }

            return;
        }

        if (!self::isIntegerLexeme($lexeme)) {
            MalformedPrimitiveRecorder::record($object, new MalformedPrimitive($propertyName, MalformedPrimitive::KIND_INTEGER, $lexeme));
        }
    }

    /**
     * Whether the text is a FHIR `integer`: a signed 32-bit value with no leading zeros.
     *
     * `positiveInt` and `unsignedInt` narrow the range further, which is a separate rule this does not
     * judge.
     */
    private static function isIntegerLexeme(string $lexeme): bool
    {
        return preg_match('/\A(0|[-+]?[1-9][0-9]*)\z/', $lexeme) === 1
            && strlen(ltrim($lexeme, '+-')) <= 10
            && (int) $lexeme >= -2147483648
            && (int) $lexeme <= 2147483647;
    }

    /**
     * The value a JSON choice element with a scalar variant is stored as.
     *
     * A choice property tells its scalar variants apart by PHP type alone: `bool` is `boolean`, `int`
     * is `integer`, and a `string` is `decimal`. So a `valueBoolean` must be held as a `bool`, or it
     * stops being a boolean. Held as decoded, `"valueBoolean": "abc"` would read as the decimal
     * variant: validation would report it as a malformed decimal as well as a malformed boolean
     * (#231), and it would be written back out as `valueDecimal`, as `1` would be as `valueInteger`.
     *
     * The same holds for an `integer` variant (#262): held as decoded, `"valueInteger": "abc"` would be
     * reported as a malformed decimal, and `"5"` or `true` re-typed without any finding.
     *
     * So a value that is not a `bool` for a boolean variant, or not an `int` for an integer variant,
     * is converted the way the XML reader converts one, after {@see recordMalformedScalar()} has kept
     * the original for validation to report. {@see jsonScalarProperty()} converts a plain `integer` or
     * `boolean` element that is not a choice with the same rule.
     *
     * @param string $phpType  the variant's PHP type
     * @param string $fhirType the variant's FHIR type
     */
    protected static function jsonChoiceScalar(mixed $value, string $phpType, string $fhirType): mixed
    {
        if ($phpType === 'bool' && $value !== null && !is_bool($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }

        if ($phpType === 'int' && is_float($value)) {
            // `(int)` wraps a float beyond the int range around, even to the opposite sign. Clamp it,
            // so it saturates as the XML reader's `(int)` on the same text does.
            return match (true) {
                $value >= PHP_INT_MAX => PHP_INT_MAX,
                $value <= PHP_INT_MIN => PHP_INT_MIN,
                default               => (int) $value,
            };
        }

        if ($phpType === 'int' && (is_string($value) || is_bool($value))) {
            return (int) $value;
        }

        if (($fhirType === 'decimal' || $fhirType === 'http://hl7.org/fhirpath/System.Decimal') && is_numeric($value)) {
            return self::decimalToLexicalString($value);
        }

        return $value;
    }

    /**
     * The value a JSON element that is not a choice is stored as, when its property holds a native scalar.
     *
     * An `integer` element such as `Questionnaire.item.maxLength` is an `IntegerPrimitive|int|null`
     * property that reads a plain value straight into its `int` slot. Held as decoded, `"abc"` fails
     * with a PHP type error, and the assignment coerces `"5"`, `true` and `1.5` with no finding. A
     * `boolean` element such as `Questionnaire.item.required` coerces `"abc"` to `true` with no finding
     * (#270). So a value for an `int` or `bool` property is recorded and converted the same way as a
     * `valueInteger` or `valueBoolean` choice (#231, #262).
     *
     * @param object      $object       the model object being read into, and the record's key
     * @param string      $propertyName the model property the value is written to
     * @param string|null $phpType      the property's PHP type; anything but `int` or `bool` is returned as decoded
     * @param mixed       $value        the decoded value
     */
    protected function jsonScalarProperty(object $object, string $propertyName, ?string $phpType, mixed $value): mixed
    {
        if ($phpType !== 'int' && $phpType !== 'bool') {
            return $value;
        }

        $this->recordMalformedScalar($object, $propertyName, $phpType, $value, 'json');

        return self::jsonChoiceScalar($value, $phpType, $phpType === 'int' ? 'integer' : 'boolean');
    }

    /**
     * Record a malformed JSON `positiveInt` or `unsignedInt` choice value and return the `int` its
     * primitive wrapper is built from.
     *
     * Those variants are held in a wrapper such as `PositiveIntPrimitive`, so they never reach
     * {@see recordMalformedScalar()} and {@see jsonChoiceScalar()} the way a bare `int` variant does.
     * Left as decoded, the wrapper's integer check would refuse the whole document for `"abc"` or
     * `true`, accept `"5"` without a finding, and wrap `1e20` around on the cast (#271).
     *
     * So the value is recorded and converted as a `valueInteger` is. A `null` passes through
     * unchanged, and so does a value for any other variant.
     *
     * @param object $object       the model object being read into, and the record's key
     * @param string $propertyName the model property the value is written to
     * @param string $fhirType     the variant's FHIR type
     * @param mixed  $value        the decoded value, already checked to be a simple value or `null`
     */
    protected function jsonWrappedIntegerScalar(object $object, string $propertyName, string $fhirType, mixed $value): mixed
    {
        if (!is_scalar($value) || !in_array($fhirType, ['positiveInt', 'unsignedInt'], true)) {
            return $value;
        }

        $this->recordMalformedScalar($object, $propertyName, 'int', $value, 'json');

        return self::jsonChoiceScalar($value, 'int', $fhirType);
    }

    // -------------------------------------------------------------------------
    // Primitive value validation (used by FHIRPrimitiveType{Json,Xml}Normalizer)
    // -------------------------------------------------------------------------

    /**
     * Create a primitive instance with value and optional extensions.
     *
     * @param array<string, mixed> $context
     */
    protected function createPrimitiveInstance(string $type, mixed $value, mixed $extensions, ?string $format = null, array $context = []): mixed
    {
        try {
            // Constructor-defaulted, not bare: a primitive wrapper carries inherited `id` and
            // `extension` slots that this method never assigns when the payload omits them, and an
            // unassigned slot throws on read rather than reading back as the declared default.
            //
            // Built before the value is validated so an unloadable type still raises
            // ReflectionException first, as reflecting the class up front used to.
            $instance = $this->instantiateWithDefaults($type);
            $accessor = self::modelAccessor();

            $accessor->writeValue($instance, 'value', $this->validateAndConvertValue($value, $type));

            if ($extensions !== null) {
                $accessor->writeValue(
                    $instance,
                    'extension',
                    $this->denormalizer !== null && is_array($extensions)
                        ? $this->denormalizeExtensionArray($extensions, $format, $context)
                        : $extensions,
                );
            }

            return $instance;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $type, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Coerce a raw primitive value to the PHP representation its FHIR primitive type requires.
     *
     * Reads the FHIRPrimitive attribute on $type and dispatches to the matching validator/parser
     * (string, integer, decimal, boolean, or temporal). Returns the value unchanged when $type
     * carries no FHIRPrimitive attribute or its primitiveType is unrecognised.
     */
    protected function validateAndConvertValue(mixed $value, string $type): mixed
    {
        if ($value === null) {
            return null;
        }

        $primitiveAttribute = $this->findFHIRPrimitiveAttribute($type);

        if ($primitiveAttribute === null) {
            return $value;
        }

        return match ($primitiveAttribute->primitiveType) {
            'string', 'code', 'uri', 'url', 'canonical', 'base64Binary',
            'oid', 'id', 'uuid', 'markdown', 'xhtml'             => $this->validateString($value),
            'date'                                               => $this->parseTemporalValue($value, FHIRDate::class),
            'time'                                               => $this->parseTemporalValue($value, FHIRTime::class),
            'dateTime'                                           => $this->parseTemporalValue($value, FHIRDateTime::class),
            'instant'                                            => $this->parseTemporalValue($value, FHIRInstant::class),
            'integer', 'positiveInt', 'unsignedInt'              => $this->validateInteger($value),
            'decimal'                                            => $this->validateDecimal($value),
            'boolean'                                            => $this->validateBoolean($value),
            default                                              => $value,
        };
    }

    protected function validateString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        throw new NotNormalizableValueException(sprintf('Expected string value, got %s', gettype($value)));
    }

    protected function validateInteger(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && is_numeric($value)) {
            $intValue = (int) $value;
            if ((string) $intValue === $value) {
                return $intValue;
            }
        }

        if (is_float($value) && $value === floor($value)) {
            return (int) $value;
        }

        throw new NotNormalizableValueException(sprintf('Expected integer value, got %s', gettype($value)));
    }

    /**
     * @return numeric-string|null
     */
    protected function validateDecimal(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_float($value)) {
            $str = rtrim(sprintf('%.14F', $value), '0');
            $str = str_ends_with($str, '.') ? $str . '0' : $str;
            assert(is_numeric($str));

            return $str;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        if (is_string($value) && is_numeric($value)) {
            return $value;
        }

        throw new NotNormalizableValueException(sprintf('Expected decimal value, got %s', gettype($value)));
    }

    protected function validateBoolean(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $lower = strtolower($value);
            if ($lower === 'true') {
                return true;
            }
            if ($lower === 'false') {
                return false;
            }
        }

        if (is_int($value)) {
            return $value !== 0;
        }

        throw new NotNormalizableValueException(sprintf('Expected boolean value, got %s', gettype($value)));
    }

    /**
     * Read a temporal lexeme, retaining it rather than aborting the document when it will not parse.
     *
     * Malformed primitive syntax is a FHIR *validation* finding, not a reason to refuse the
     * document: the reference validator reads `primitive-bad.xml` end to end and reports forty
     * located errors, one per bad primitive. Throwing here surfaced only the first bad temporal and
     * lost the other thirty-nine — the document never reached the validator at all.
     *
     * The lexeme is therefore kept on the value object ({@see FHIRTemporalValue::unparsed()}), where
     * validation locates it and reports it, and serialization writes it back exactly as supplied.
     *
     * @param class-string<FHIRTemporalValue> $class
     */
    protected function parseTemporalValue(mixed $value, string $class): ?FHIRTemporalValue
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof $class) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (is_string($value)) {
            try {
                return $class::parse($value);
            } catch (\Throwable $e) {
                return $class::unparsed($value, $e->getMessage());
            }
        }

        throw new NotNormalizableValueException(sprintf('Expected %s value, got %s', $class, gettype($value)));
    }

    /**
     * Build a typed complex extension, or say why it cannot be built so the caller can read it plain.
     *
     * A typed complex extension needs every required sub-extension, so `fromSubExtensions()` refuses
     * a document that omits one. That is a validation finding, not a reason to refuse the document:
     * the reference validator reads `patient-extension-complex-bad1.xml` and reports the missing
     * slice. Throwing here lost every other finding in the document.
     *
     * Sub-extensions the typed class does not declare are kept on it, after its own.
     *
     * @param class-string<FHIRComplexExtensionInterface> $class         the typed class the element resolved to
     * @param array<FHIRExtensionInterface>               $subExtensions the element's sub-extensions, already read
     * @param string|null                                 $id            the element's id
     *
     * @return FHIRComplexExtensionInterface|IncompleteComplexExtension the typed extension, or the
     *                                                                  record of why the caller must
     *                                                                  read the element as plain
     *                                                                  `Extension` instead
     */
    protected function buildComplexExtension(string $class, array $subExtensions, ?string $id): FHIRComplexExtensionInterface|IncompleteComplexExtension
    {
        try {
            $built = $class::fromSubExtensions($subExtensions, $id);
        } catch (\InvalidArgumentException $e) {
            // The generated guard names the slice in a fixed form (FHIRExtensionGenerator,
            // buildFromSubExtensionsMethod). Any other refusal is still recorded, without a slice.
            $sliceName = preg_match('/^Required sub-extension "([^"]+)"/', $e->getMessage(), $m) === 1 ? $m[1] : null;

            return new IncompleteComplexExtension($class, $sliceName, $e->getMessage());
        }

        // The constructor rebuilt the extension list from the slices it declares. Put back what it
        // did not take, so it is written out again and validation can see it.
        /** @var list<FHIRExtensionInterface> $declared */
        $declared = self::modelAccessor()->readInitializedValue($built, 'extension') ?? [];
        $leftOver = ComplexExtensionSubExtensions::undeclared(array_values($subExtensions), $declared);

        if ($leftOver !== []) {
            self::modelAccessor()->writeValue($built, 'extension', [...$declared, ...$leftOver]);
        }

        return $built;
    }

    /**
     * The nearest ancestor of a typed complex extension that is not itself one: the version's `Extension`.
     *
     * Reading the element as this class keeps its url, id and sub-extensions exactly as written. It
     * is only a valid substitute where the slot takes any extension: an entry of an `extension` list,
     * or a caller that asked for `Extension` or `FHIRExtensionInterface`. A caller that asked for the
     * typed class itself gets the original refusal instead of an object of the wrong class.
     *
     * @param class-string               $class            the typed complex extension class
     * @param string                     $declaredType     the type the caller asked to denormalize into
     * @param bool                       $isExtensionEntry whether the object fills an `extension` list
     *                                                     entry ({@see self::EXTENSION_LIST_ENTRY_CONTEXT_KEY})
     * @param IncompleteComplexExtension $why              why the typed class could not be built
     *
     * @return class-string the plain extension class to read the element as instead
     *
     * @throws NotNormalizableValueException when the slot cannot hold the plain class
     */
    protected static function plainExtensionClassOf(string $class, string $declaredType, bool $isExtensionEntry, IncompleteComplexExtension $why): string
    {
        $plain = $class;

        while (is_a($plain, FHIRComplexExtensionInterface::class, true)) {
            $parent = get_parent_class($plain);

            if ($parent === false) {
                break;
            }

            $plain = $parent;
        }

        if (is_a($plain, FHIRComplexExtensionInterface::class, true) || (!$isExtensionEntry && !is_a($plain, $declaredType, true))) {
            throw new NotNormalizableValueException($why->reason);
        }

        return $plain;
    }

    // -------------------------------------------------------------------------
    // XML helpers
    // -------------------------------------------------------------------------

    /**
     * Extract the resource element name from XML data for polymorphic resource properties.
     *
     * In FHIR XML, polymorphic resource properties contain a nested element whose name
     * indicates the resource type: <resource><Patient>...</Patient></resource>
     */
    protected function extractResourceElementName(mixed $value): ?string
    {
        if (!is_array($value)) {
            return null;
        }

        foreach ($value as $key => $data) {
            if (!str_starts_with($key, '@') && !str_starts_with($key, '#')) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Unwrap a FHIR XML value encoded as ['@value' => '...', '#' => ''] by Symfony's XmlEncoder.
     */
    /**
     * Reject a repeated XML element landing on a single-valued property.
     *
     * XML has no array syntax: repetition is expressed by repeating the element, so
     * `<subject/><subject/>` decodes to a *list* while one `<subject/>` decodes to a map. A property
     * the model declares as `0..1` therefore receives a list only when the document exceeds its
     * maximum cardinality — `Composition.subject` is `0..1`, and `bundle-dual-subject.xml` supplies
     * two.
     *
     * Without this guard the list reached the complex-type normalizer, whose element loop assumes
     * string keys, and `str_starts_with(0, '@')` raised a `TypeError`. That surfaced as an opaque
     * "Format error (xml)" naming neither the element nor the real problem — and because a failed
     * deserialization is seeded as one error, it coincidentally matched the Java reference validator's
     * single cardinality error and looked correct.
     *
     * The model cannot hold both values, so this is fatal for the document rather than something
     * validation can report later. The message says which element and how many, mirroring Java's
     * "max allowed = 1, but found 2".
     *
     * @throws FHIRSerializationException when $value repeats and the property cannot hold a list
     */
    protected static function assertSingleValuedElement(string $elementName, mixed $value, string $ownerType): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < 2) {
            return;
        }

        throw FHIRConformanceViolationException::inFormat('xml', sprintf('%s.%s: max allowed = 1, but found %d', self::shortTypeName($ownerType), $elementName, count($value)));
    }

    /**
     * Reject a repeating element supplied as anything other than a JSON array.
     *
     * FHIR JSON represents a `0..*` element as an array, always — even for a single occurrence. An
     * object or a bare string, number or boolean there is malformed, and the HL7 Java reference
     * validator reports it as an error ("The property reasonCode must be a JSON Array, not an
     * Object", "The property profile must be a JSON Array, not a Primitive property"), so accepting
     * it leniently would make us pass documents the oracle rejects.
     *
     * The alternative is worse than a wrong answer. Iterating an object walks its *fields* into the
     * item normalizer, where an integer key reaches `str_starts_with()` and raises a `TypeError`
     * reported only as an opaque "Format error (json)". A bare value reaches the model's `array`
     * property and fails with "Cannot assign string to property … of type array" (#263).
     *
     * A `null` for the whole element is refused the same way ("must be a JSON Array, not a Null"),
     * as the reference validator does; unguarded, it reaches the same `array` property and fails with
     * "Cannot assign null to property … of type array" (#268). A `null` *item* inside the array is a
     * different case and stays legal: it lines a repeating primitive up with its `_name` array.
     *
     * @throws FHIRSerializationException when $value is an object, a bare value or null rather than a list
     */
    protected static function assertRepeatingElementIsArray(string $elementName, mixed $value, string $ownerType): void
    {
        if (is_array($value) && array_is_list($value)) {
            return;
        }

        $found = match (true) {
            $value === null  => 'a Null',
            is_array($value) => 'an Object',
            default          => 'a Primitive property',
        };

        throw FHIRConformanceViolationException::inFormat('json', sprintf('The property %s must be a JSON Array, not %s (at %s)', $elementName, $found, self::shortTypeName($ownerType)));
    }

    /**
     * Reject a JSON object or array supplied where FHIR JSON requires a single primitive value.
     *
     * A primitive is a bare JSON string, number or boolean; its `id` and extensions travel in the
     * `_name` sibling, never inside the value. Callers must run this before the primitive normalizer,
     * which reads a one-key object or array as its only value: unguarded, `"valueString": {"text":
     * "x"}` becomes `"x"` and nothing is left for validation to report (#230). A bare `bool` or `int`
     * property would instead fail with an opaque type error.
     *
     * This is a shape error, so it is refused like {@see self::assertRepeatingElementIsArray()} and
     * {@see self::assertIsJsonObject()} rather than recorded for validation the way
     * malformed `boolean` text is. The message follows the reference validator's "The property …
     * must be a simple value, not an Object".
     *
     * `null` passes: FHIR uses it as a placeholder that aligns a repeating primitive with its `_name`
     * extension array.
     *
     * @throws FHIRSerializationException when $value is a JSON object or array
     */
    protected static function assertPrimitiveIsSimpleValue(string $elementName, mixed $value, string $ownerType): void
    {
        if (!is_array($value)) {
            return;
        }

        // `json_decode(..., true)` gives a JSON array as a list and a JSON object as a map. An object
        // it would give as a list, such as `{}`, carries FHIRJsonEncoder's marker and so is a map too.
        $found = array_is_list($value) ? 'an Array' : 'an Object';

        throw FHIRConformanceViolationException::inFormat('json', sprintf('The property %s must be a simple value, not %s (at %s)', $elementName, $found, self::shortTypeName($ownerType)));
    }

    /**
     * Check the JSON shape of a property before it is read.
     *
     * A repeating property of any kind must be a JSON array. A primitive or scalar property must
     * also hold simple values: the value itself when single-valued, each item when repeating, with
     * `null` allowed as an item. Any other property must hold JSON objects in the same way, except
     * that `null` is not allowed as an item.
     *
     * @throws FHIRSerializationException when the value has the wrong JSON shape
     */
    protected static function assertJsonPropertyShape(?PropertyMetadata $meta, string $elementName, mixed $value, string $ownerType): void
    {
        if ($meta === null) {
            return;
        }

        if ($meta->isArray) {
            self::assertRepeatingElementIsArray($elementName, $value, $ownerType);
        }

        if ($meta->propertyKind !== 'primitive' && $meta->propertyKind !== 'scalar') {
            if ($meta->isArray) {
                self::assertItemsAreJsonObjects($elementName, $value, $ownerType);
            } elseif (in_array($meta->propertyKind, ['complex', 'backbone', 'resource'], true)) {
                self::assertIsJsonObject($elementName, $value, $ownerType);
            }

            return;
        }

        if (!$meta->isArray) {
            self::assertPrimitiveIsSimpleValue($elementName, $value, $ownerType);

            return;
        }

        if (!is_array($value)) {
            return;
        }

        foreach ($value as $item) {
            self::assertPrimitiveIsSimpleValue($elementName, $item, $ownerType);
        }
    }

    /**
     * Check the JSON shape of an `extension` that is read outside the property loop, and so past
     * {@see self::assertJsonPropertyShape()}: a typed complex extension's, or a primitive's.
     *
     * @phpstan-assert list<mixed> $value
     *
     * @throws FHIRSerializationException when $value is not an array of JSON objects
     */
    protected static function assertExtensionListShape(mixed $value, string $ownerType): void
    {
        self::assertRepeatingElementIsArray('extension', $value, $ownerType);
        self::assertItemsAreJsonObjects('extension', $value, $ownerType);
    }

    /**
     * Reject a repeating complex element holding an item that is not a JSON object (#279).
     *
     * Unguarded, `"extension": ["x"]` reached the model as a string, and validation then failed with
     * a `TypeError` on it.
     *
     * @throws FHIRSerializationException when an item is a bare value, null or an array
     */
    private static function assertItemsAreJsonObjects(string $elementName, mixed $items, string $ownerType): void
    {
        if (!is_array($items)) {
            return;
        }

        foreach ($items as $index => $item) {
            self::assertIsJsonObject($elementName, $item, $ownerType, $index);
        }
    }

    /**
     * Reject anything but a JSON object where a complex element belongs.
     *
     * The HL7 Java reference validator reports "The property maritalStatus must be an Object, not a
     * Primitive property (at Patient.maritalStatus)". For one item of a list it says "must be an
     * Array" instead, which names the wrong shape, so the wording for a single element is used there
     * too, with the item's index.
     *
     * Two values pass that are not JSON objects as decoded. `[]` is also what `{}` decodes to without
     * FHIRJsonEncoder, and validation reports an empty element under `ele-1`. A model object is a sub-extension that a
     * typed complex extension already read and hands back to the generic read.
     *
     * @param int|string|null $index the item's position when the element repeats, null when it does not
     *
     * @throws FHIRSerializationException when $value is a bare value, null or a JSON array
     */
    private static function assertIsJsonObject(string $elementName, mixed $value, string $ownerType, int|string|null $index = null): void
    {
        if (is_object($value) || (is_array($value) && ($value === [] || !array_is_list($value)))) {
            return;
        }

        $found = match (true) {
            $value === null  => 'a Null',
            is_array($value) => 'an Array',
            default          => 'a Primitive property',
        };
        $position = $index === null ? '' : sprintf('[%s]', $index);

        throw FHIRConformanceViolationException::inFormat('json', sprintf('The property %1$s must be an Object, not %2$s (at %3$s.%1$s%4$s)', $elementName, $found, self::shortTypeName($ownerType), $position));
    }

    /**
     * Check the JSON shape of a choice variant before it is read.
     *
     * $phpType is the variant's PHP type: a builtin (`bool`, `int`, `string`) for the variants
     * generated as bare scalars, a primitive wrapper class, or a complex type. The first two must
     * hold a simple value and the last a JSON object.
     *
     * @param string $jsonKey the variant's JSON name, such as `valueString`
     *
     * @throws FHIRSerializationException when a primitive variant holds a JSON object or array, or a
     *                                    complex variant anything but a JSON object
     */
    protected function assertJsonChoiceVariantShape(string $jsonKey, string $phpType, mixed $value, string $ownerType): void
    {
        if ($this->isBuiltinType($phpType) || $this->hasFHIRPrimitiveAttribute($phpType)) {
            self::assertPrimitiveIsSimpleValue($jsonKey, $value, $ownerType);

            return;
        }

        self::assertIsJsonObject($jsonKey, $value, $ownerType);
    }

    /**
     * Was this XML element present in the document but carrying nothing an element can hold?
     *
     * Symfony's XmlEncoder decodes `<entry/>` and `<code>\n</code>` to the empty or whitespace-only
     * string, and `<entry><!-- c --></entry>` to the empty array — three spellings of the same fact.
     *
     * That is a *validation* finding, not a reason to refuse the document: the reference validator
     * reads `list-empty1.xml` end to end and reports ele-1 ("Element must have some content") at the
     * offending path. Refusing it lost the whole file. Callers therefore substitute `[]` — an element
     * that is present with no children — and let `ele-1` on {@see Element} report it.
     */
    protected static function isEmptyXmlElement(mixed $value): bool
    {
        return $value === [] || (is_string($value) && trim($value) === '');
    }

    /**
     * The occurrences of an XML `<extension>` or `<modifierExtension>` element, each as its decoded map.
     *
     * XmlEncoder decodes one occurrence to its own map and two or more to a list of them, so a lone
     * map is wrapped. An occurrence with nothing in it decodes to a string or to `[]`; it becomes an
     * empty map, which reads as an empty Extension that validation reports under `ele-1`. Passed on
     * as a string, it reached the model and validation failed with a `TypeError`.
     *
     * An item that is already a model object is a sub-extension a typed complex extension read first.
     *
     * @return list<array<mixed>|object>
     *
     * @throws FHIRSerializationException when an occurrence holds only text, which the model cannot
     */
    protected static function xmlExtensionItems(mixed $value, string $elementName, string $ownerType): array
    {
        $occurrences = is_array($value) && $value !== [] && array_is_list($value) ? $value : [$value];
        $items       = [];

        foreach ($occurrences as $occurrence) {
            if (self::isEmptyXmlElement($occurrence)) {
                $items[] = [];
            } elseif (is_array($occurrence) || is_object($occurrence)) {
                $items[] = $occurrence;
            } else {
                throw FHIRConformanceViolationException::inFormat('xml', sprintf("Text should not be present ('%s') (at %s.%s)", is_scalar($occurrence) ? trim((string) $occurrence) : '', self::shortTypeName($ownerType), $elementName));
            }
        }

        return $items;
    }

    /**
     * The FHIR type name for a generated class, for messages a reader can match against the spec.
     *
     * Reads the class's own structural attribute, so the message says `Composition.subject` rather
     * than `CompositionResource.subject`, `Dosage.doseAndRate.type` rather than
     * `DosageDoseAndRate.type`, and `Group.member` rather than `ActualGroupProfile.member` -- lining
     * up with the reference validator's wording, which is what the conformance corpus compares
     * against.
     *
     * Do not be tempted to drop this and use the short class name: it is right only for the ordinary
     * complex types (`Coding` really is `Coding`), which is precisely why a version of this that
     * always fell through to the class name went unnoticed.
     */
    private static function shortTypeName(string $fqcn): string
    {
        $declared = self::structureKinds()->declaredFhirTypeName($fqcn);

        if ($declared !== null) {
            return $declared;
        }

        // No declared name: an unloadable string, or a subclass carrying no structural attribute of
        // its own. Both fall back to the class's short name.
        $tail = strrchr($fqcn, '\\');

        return $tail === false ? $fqcn : substr($tail, 1);
    }

    protected function unwrapXmlValue(mixed $value, ?string $propertyType = null): mixed
    {
        if (is_array($value) && array_key_exists('@value', $value)) {
            $otherKeys = array_diff(array_keys($value), ['@value', '#']);
            if (empty($otherKeys)) {
                $value = $value['@value'];
            }
        }

        if ($propertyType === 'bool' && is_string($value)) {
            return $value === 'true';
        }

        // Any text, not only numeric text: assigning `value="abc"` to an `int` property would fail with
        // a PHP type error. Every caller has already recorded malformed text for validation, so `(int)`
        // stores it as the choice path does (#270).
        if ($propertyType === 'int' && is_string($value)) {
            return (int) $value;
        }

        if ($propertyType === 'float' && is_string($value) && is_numeric($value)) {
            return (float) $value;
        }

        if ($propertyType === 'array') {
            $value = $this->stripXmlMetaKeys(is_array($value) ? $value : [$value]);
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    protected function stripXmlMetaKeys(array $data): array
    {
        // Edits in place rather than rebuilding: every nesting level of an XML array property passes
        // its whole subtree through here again, and most subtrees carry no '#' key at all. Leaving
        // those untouched lets PHP's copy-on-write share them instead of copying them at each level.
        foreach ($data as $key => $value) {
            if (is_string($key) && str_starts_with($key, '#')) {
                unset($data[$key]);

                continue;
            }

            if (is_array($value) && $value !== []) {
                $stripped = $this->stripXmlMetaKeys($value);

                if ($stripped !== $value) {
                    $data[$key] = $stripped;
                }
            }
        }

        return $data;
    }

    // -------------------------------------------------------------------------
    // Metadata helpers
    // -------------------------------------------------------------------------

    /**
     * @return array<string, PropertyMetadata>
     */
    protected function getPropertyMetadataMap(object $object): array
    {
        return $this->metadataExtractor->getPropertyMetadataProvider()->getPropertyMetadata(get_class($object));
    }

    /**
     * @param list<PropertyVariantMetadata> $variants
     *
     * @return array{0: string, 1: string, 2: string}|null [propertyKind, jsonKey, fhirType] or null
     */
    protected function resolveChoiceVariant(mixed $value, array $variants): ?array
    {
        $variant = $this->resolveVariant($value, $variants);

        return $variant === null ? null : [$variant->propertyKind, $variant->jsonKey, $variant->fhirType];
    }

    /**
     * The first variant this value satisfies, walking the list in order.
     *
     * Order is load-bearing and belongs to whoever built the list: the walk returns the FIRST match,
     * so a supertype listed ahead of its subtype steals the match and the value serializes under the
     * wrong variant — silently, with structurally valid output. Both callers depend on this, which is
     * why the walk lives in one place: `resolveChoiceVariant()` needs the FHIR element name for a
     * `value[x]` choice, and the CDA polymorphic path needs the published type name for an `xsi:type`
     * attribute.
     *
     * @param mixed                         $value    The value occupying the polymorphic slot
     * @param list<PropertyVariantMetadata> $variants Candidate variants, ordered subclass-before-superclass
     *
     * @return PropertyVariantMetadata|null The matched variant, or null when the value fits none
     */
    protected function resolveVariant(mixed $value, array $variants): ?PropertyVariantMetadata
    {
        /** @var array<string, string> */
        static $phpToGettype = ['bool' => 'boolean', 'int' => 'integer', 'float' => 'double', 'string' => 'string'];

        foreach ($variants as $variant) {
            if ($variant->isBuiltin) {
                if (gettype($value) === ($phpToGettype[$variant->phpType] ?? '')) {
                    return $variant;
                }

                // A boolean/integer/decimal variant holds its primitive wrapper when the value carries
                // an extension (#207); the wrapper names the variant's FHIR type.
                if (is_object($value) && $this->findFHIRPrimitiveAttribute($value::class)?->primitiveType === $variant->fhirType) {
                    return $variant;
                }
            } elseif (is_object($value) && $value instanceof $variant->phpType) {
                return $variant;
            }
        }

        return null;
    }

    /**
     * @param array<string, PropertyMetadata> $metaMap
     * @param string|null                     $className pass the FQCN to enable O(1) lookup via per-class index cache
     *
     * @return array{0: string, 1: string, 2: string}|null [propertyName, phpType, fhirType] or null
     */
    protected function findChoicePropertyByKey(array $metaMap, string $elementKey, ?string $className = null): ?array
    {
        if ($className !== null) {
            /** @var class-string $className */
            if (!isset(self::$choiceKeyIndexCache[$className])) {
                $index = [];
                foreach ($metaMap as $propertyName => $meta) {
                    if ($meta->isChoice && !empty($meta->variants)) {
                        foreach ($meta->variants as $variant) {
                            $index[$variant->jsonKey] = [$propertyName, $variant->phpType, $variant->fhirType];
                        }
                    }
                }
                self::$choiceKeyIndexCache[$className] = $index;
            }

            return self::$choiceKeyIndexCache[$className][$elementKey] ?? null;
        }

        foreach ($metaMap as $propertyName => $meta) {
            if ($meta->isChoice && !empty($meta->variants)) {
                foreach ($meta->variants as $variant) {
                    if ($variant->jsonKey === $elementKey) {
                        return [$propertyName, $variant->phpType, $variant->fhirType];
                    }
                }
            }
        }

        return null;
    }

    protected function isChoiceElement(string $propertyName): bool
    {
        return str_starts_with($propertyName, 'value') && strlen($propertyName) > 5;
    }

    /**
     * The property's declared type name, or null when it declares a union.
     *
     * One union answers with its scalar: a boolean/integer/decimal element, declared as its primitive
     * wrapper plus a native scalar (`BooleanPrimitive|bool|null`, #207). Its value is read as the
     * scalar, as it was before the wrapper joined the union; the wrapper is built only when the
     * element carries an extension.
     */
    protected function getPropertyType(object|string $subject, string $propertyName): ?string
    {
        return self::modelAccessor()->declaredTypeOf($subject, $propertyName)
            ?? $this->wrappableScalarTypeOf($subject, $propertyName);
    }

    /**
     * The native scalar of a `<Wrapper>|<scalar>|null` boolean/integer/decimal property, or null.
     */
    protected function wrappableScalarTypeOf(object|string $subject, string $propertyName): ?string
    {
        $cacheKey = (is_object($subject) ? $subject::class : $subject) . '::' . $propertyName;

        if (!array_key_exists($cacheKey, self::$wrappableScalarTypeCache)) {
            self::$wrappableScalarTypeCache[$cacheKey] = $this->resolveWrappableScalarType($subject, $propertyName);
        }

        return self::$wrappableScalarTypeCache[$cacheKey];
    }

    private function resolveWrappableScalarType(object|string $subject, string $propertyName): ?string
    {
        $wrapper = self::modelAccessor()->declaredClassOf($subject, $propertyName);
        if ($wrapper === null) {
            return null;
        }

        $scalar = match ($this->findFHIRPrimitiveAttribute($wrapper)?->primitiveType) {
            'boolean' => 'bool',
            'integer' => 'int',
            'decimal' => 'string',
            default   => null,
        };

        if ($scalar === null || (is_string($subject) && !class_exists($subject))) {
            return null;
        }

        $type    = (new \ReflectionProperty($subject, $propertyName))->getType();
        $members = $type instanceof \ReflectionUnionType ? $type->getTypes() : [];
        $names   = array_values(array_diff(
            array_map(static fn (\ReflectionType $t): string => $t instanceof \ReflectionNamedType ? $t->getName() : '', $members),
            ['null'],
        ));
        sort($names);
        $expected = [$wrapper, $scalar];
        sort($expected);

        return $names === $expected ? $scalar : null;
    }

    /**
     * Resolve the first class/interface type a property declares, ignoring builtins and null.
     *
     * For a named type, returns its name when it is not a builtin. For a union type (e.g.
     * FHIRString|null), returns the first non-builtin, non-null member. Returns null when the
     * property has no usable class type — typically a primitive whose value cannot hold extensions.
     */
    protected function getFirstNonBuiltinTypeFromProperty(object|string $subject, string $propertyName): ?string
    {
        return self::modelAccessor()->declaredClassOf($subject, $propertyName);
    }

    /**
     * @param object|string                   $subject An instance or class name owning the sibling properties
     * @param array<string, PropertyMetadata> $metaMap
     */
    protected function resolvePrimitiveArrayItemClass(object|string $subject, string $fhirType, array $metaMap): ?string
    {
        foreach ($metaMap as $siblingName => $siblingMeta) {
            if ($siblingMeta->propertyKind !== 'primitive' || $siblingMeta->isArray || $siblingMeta->fhirType !== $fhirType) {
                continue;
            }

            if (!self::modelAccessor()->hasProperty($subject, $siblingName)) {
                continue;
            }

            $primitiveClass = $this->getFirstNonBuiltinTypeFromProperty($subject, $siblingName);
            if ($primitiveClass !== null) {
                return $primitiveClass;
            }
        }

        return null;
    }

    /**
     * Normalize a repeating primitive (`given`, `origin`) for XML: one element per item.
     *
     * A wrapper item writes its `id`, value and extensions; a native scalar item, as a repeating
     * boolean/integer/decimal holds, writes `value="…"`. An item left with nothing to write, such as an
     * extension-only item when extensions are excluded, is dropped rather than written as an empty
     * element.
     *
     * @param array<mixed>         $items
     * @param array<string, mixed> $context
     *
     * @return list<mixed>|null
     */
    protected function normalizePrimitiveArrayForXml(array $items, array $context, bool $includeExtensions): ?array
    {
        $result = [];

        foreach ($items as $item) {
            if ($this->isPrimitiveWithExtensions($item)) {
                $normalized = $this->normalizePrimitiveWithExtensions($item, 'xml', $context, $includeExtensions);
            } elseif (is_scalar($item)) {
                $normalized = $this->wrapScalarForXml($item);
            } else {
                continue;
            }

            if ($normalized !== null) {
                $result[] = $normalized;
            }
        }

        return $result === [] ? null : $result;
    }

    /**
     * Read a repeating boolean/integer/decimal element from XML, such as
     * `TestScript.metadata.capability.origin`.
     *
     * An item that carries an `id` or an extension becomes its primitive wrapper; any other item is
     * stored as the native scalar its property declares (`int`, a numeric `string`, or `bool`).
     *
     * @param array<string, mixed> $context
     *
     * @return list<mixed>
     */
    protected function denormalizeScalarArrayFromXml(object $owner, string $propertyName, PropertyMetadata $meta, mixed $value, array $context): array
    {
        $items   = is_array($value) && array_is_list($value) ? $value : [$value];
        $wrapper = $this->corePrimitiveClass($meta->fhirType);
        $result  = [];

        foreach ($items as $item) {
            $carriesElementData = is_array($item)
                && (isset($item['extension']) || (isset($item['@id']) && is_string($item['@id'])));

            if ($carriesElementData && $wrapper !== null) {
                $wrapped = $this->wrapScalarLeniently($owner, $propertyName, $wrapper, $item, 'xml', $context);
                if ($wrapped !== null) {
                    $result[] = $wrapped;
                }

                continue;
            }

            $raw = is_array($item) ? ($item['@value'] ?? null) : $item;
            if (!is_scalar($raw)) {
                continue;
            }

            $phpType = self::scalarPhpTypeOf($meta->fhirType);
            $this->recordMalformedScalar($owner, $propertyName, $phpType, $item, 'xml');
            $result[] = self::lenientXmlScalar($raw, $phpType);
        }

        return $result;
    }

    /**
     * Build the wrapper for a boolean/integer/decimal element that carries an `id` or extensions.
     *
     * The value is read as the plain scalar is (#262, #270, #271): a malformed lexeme is recorded for
     * validation and stored leniently, so one bad value never aborts the document. A boolean or
     * integer is coerced; a decimal keeps its text.
     *
     * @param mixed                $raw     XML: the decoded element (`['@value' => …, '@id' => …]`);
     *                                      JSON: the item's scalar value, whose `_x` data is applied after
     * @param array<string, mixed> $context
     */
    protected function wrapScalarLeniently(object $owner, string $propertyName, string $wrapperClass, mixed $raw, string $format, array $context): ?object
    {
        // Captured before the impure calls below, which PHPStan treats as resetting it to nullable.
        $denormalizer = $this->denormalizer;
        if ($denormalizer === null) {
            return null;
        }

        $phpType = self::scalarPhpTypeOf($this->findFHIRPrimitiveAttribute($wrapperClass)->primitiveType ?? '');
        $this->recordMalformedScalar($owner, $propertyName, $phpType, $raw, $format);

        // Everything but the value (`@id`, extensions) is read by the wrapper's own normalizer.
        $elementData = is_array($raw) ? array_diff_key($raw, ['@value' => true]) : [];
        $lexeme      = is_array($raw) ? ($raw['@value'] ?? null) : $raw;
        $wrapper     = $denormalizer->denormalize($elementData === [] ? null : $elementData, $wrapperClass, $format, $context);

        if (!is_object($wrapper)) {
            return null;
        }

        if (is_scalar($lexeme)) {
            $value = match (true) {
                $format === 'json' && $phpType !== null                      => self::jsonChoiceScalar($lexeme, $phpType, $phpType === 'int' ? 'integer' : 'boolean'),
                $format === 'json' && (is_float($lexeme) || is_int($lexeme)) => self::decimalToLexicalString($lexeme),
                default                                                      => self::lenientXmlScalar($lexeme, $phpType),
            };
            self::modelAccessor()->writeValue($wrapper, 'value', $value);
        }

        return $wrapper;
    }

    /**
     * The native PHP type a boolean or integer-family FHIR primitive is held as, or null for any other.
     */
    private static function scalarPhpTypeOf(string $fhirType): ?string
    {
        return match ($fhirType) {
            'boolean'                               => 'bool',
            'integer', 'positiveInt', 'unsignedInt' => 'int',
            default                                 => null,
        };
    }

    /**
     * Read a boolean or integer lexeme as the plain XML scalar branch does: `true` only for `'true'`,
     * and integer text cast, so `abc` reads as 0 (#270). Decimal text is kept as is.
     */
    private static function lenientXmlScalar(bool|int|float|string $lexeme, ?string $phpType): bool|int|string
    {
        return match ($phpType) {
            'bool'  => $lexeme === true || $lexeme === 'true',
            'int'   => (int) $lexeme,
            default => is_bool($lexeme) ? ($lexeme ? 'true' : 'false') : (string) $lexeme,
        };
    }

    /**
     * The core wrapper class for a FHIR primitive type in this normalizer's FHIR version, or null
     * when there is none.
     */
    protected function corePrimitiveClass(string $fhirType): ?string
    {
        $class = FhirVersion::from($this->fhirVersion)->primitiveFqcn($fhirType);

        return class_exists($class) && $this->hasFHIRPrimitiveAttribute($class) ? $class : null;
    }

    /**
     * Render a JSON-decoded number as the FHIR `decimal` lexical form it was written in.
     *
     * Generated models store `decimal` as a string precisely to keep the author's precision, but
     * `json_decode()` has already turned `101.0` into PHP float `101.0`, and `(string)` on that float
     * loses two things:
     *
     *  - the decimal point — `(string) 101.0` is `"101"`, which reads as an integer. FHIRPath type
     *    detection for choice elements sniffs for a `.` to tell `decimal` from `integer`
     *    (`FHIRPathEvaluator::resolveChoiceVariantType()`), so `probability is decimal` came out false
     *    and `ras-2` (`probability is decimal implies (probability as decimal) <= 100`) short-circuited
     *    to a silent pass on a probability of 101;
     *  - significant digits — the cast honours `precision` (14), so `1.23456789012345678` became
     *    `"1.2345678901235"`.
     *
     * `JSON_PRESERVE_ZERO_FRACTION` keeps the `.0` that both the cast and a plain `json_encode()` drop,
     * and `serialize_precision = -1` makes it the shortest representation that round-trips exactly.
     * Integers are left as written: JSON `101` for a decimal element is lexically `"101"`, and inventing
     * a fraction there would change serialized output.
     */
    protected static function decimalToLexicalString(mixed $value): string
    {
        if (is_float($value)) {
            $encoded = json_encode($value, JSON_PRESERVE_ZERO_FRACTION);
            if (is_string($encoded)) {
                return $encoded;
            }
        }

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Instantiate a class the way `newInstanceWithoutConstructor()` cannot: in the state PHP's own
     * constructor would have produced.
     *
     * The denormalizers bypass the constructor, so every property the constructor would have
     * defaulted is left *uninitialized* instead — a third state the model never declared, and the
     * only one that throws on read:
     *
     *  - reading `$resource->item` or `$patient->gender` raises "must not be accessed before
     *    initialization" for consumers, and `?->` does not help (null-safe guards against null,
     *    which uninitialized is not);
     *  - Symfony's `PropertyMetadata::getPropertyValue()` maps the uninitialized slot to `null`, and
     *    `CountValidator` returns early on null, so every generated `#[Count(min: 1)]` was dead.
     *
     * The guarantee made here is a single one — *a denormalized instance is in the same state the
     * constructor would have produced* — rather than a list of per-type special cases: every
     * uninitialized public property whose constructor parameter declares a default gets that
     * default. Generated models declare repeating elements as `public array $x = []` and optional
     * elements as `public ?T $x = null`, so both come out right from the same rule. Matching is by
     * parameter *name*, resolved across the whole class hierarchy rather than the most-derived
     * constructor alone; see `constructorDefaults()` for which parameters a child constructor hides.
     *
     * Where no constructor default exists the property is left uninitialized — that is genuinely the
     * model's choice and not an artefact. The one exception is a non-nullable `array`, which is
     * still filled with `[]`: FHIR has no representation for an absent repeating element, so `[]` is
     * the only state it can be in.
     *
     * @param object|string $subject An instance or class name to build from
     */
    protected function instantiateWithDefaults(object|string $subject): object
    {
        return self::modelAccessor()->instantiateWithDefaults($subject);
    }

    /**
     * Constructor parameter name → default value, for every parameter that declares one anywhere in
     * the class hierarchy.
     *
     * The whole chain is walked because generated subclasses narrow their signature and forward the
     * rest to `parent::__construct()`, and which parameters that hides depends on the kind. A
     * code-type wrapper declares only `__construct(?string $value = null)`, so its ancestor's `id`
     * and `extension` are the invisible ones. A typed extension declares `id` and its own
     * `value<Type>`, but supplies `url` as a computed argument, and does the same for the inherited
     * `value` whenever it narrows to a typed one. Ancestors are merged first so the most-derived
     * declaration wins on any name they share.
     *
     * Cached per concrete class: defaults are constant expressions (null, scalars, arrays, enum
     * cases), all of which are immutable or copied on assignment, so one resolved value is safely
     * shared across instances.
     *
     * @param object|string $subject An instance or class name to read constructor defaults from
     *
     * @return array<string, mixed>
     */
    private static function constructorDefaults(object|string $subject): array
    {
        return self::modelAccessor()->constructorDefaults($subject);
    }

    /**
     * Instantiate an object of the given class, providing constructor default values if a constructor exists.
     *
     * @param object|string $subject An instance or class name to build from
     */
    protected function instantiateWithConstructorDefaults(object|string $subject): object
    {
        return self::modelAccessor()->instantiateWithConstructorDefaults($subject);
    }

    /**
     * For simple typed extensions, copy the first initialised `value*` property back to the inherited `value` slot.
     *
     * @param object $object The extension instance to normalize in place
     */
    protected function copyTypedExtensionValueBack(object $object): void
    {
        self::modelAccessor()->copyTypedExtensionValueBack($object);
    }

    /**
     * Decide whether a value should be dropped from serialized output.
     *
     * Omits nulls and empty arrays only when the context opts in (omitNullValues / omitEmptyArrays),
     * but always omits empty strings since FHIR has no representation for an empty primitive value.
     */
    protected function shouldOmitValue(mixed $value, FHIRSerializationContext $context): bool
    {
        if ($value === null && $context->omitNullValues) {
            return true;
        }

        if (is_array($value) && empty($value) && $context->omitEmptyArrays) {
            return true;
        }

        if (is_string($value) && $value === '') {
            return true;
        }

        return false;
    }

    /**
     * Re-type a numeric-string scalar to the native JSON number its FHIR type requires.
     *
     * FHIR JSON represents decimals as JSON numbers and integers as JSON integers, so a value
     * carried internally as a numeric string is cast to float or int based on the property's
     * FHIR type. Non-scalar, non-numeric, or non-'scalar'-kind values are returned untouched.
     */
    protected function castNumericScalarForJson(mixed $value, ?PropertyMetadata $meta): mixed
    {
        if ($meta === null || $meta->propertyKind !== 'scalar' || !is_string($value) || !is_numeric($value)) {
            return $value;
        }

        return match ($meta->fhirType) {
            'decimal', 'http://hl7.org/fhirpath/System.Decimal' => (float) $value,
            'integer', 'http://hl7.org/fhirpath/System.Integer',
            'unsignedInt', 'positiveInt'                        => (int) $value,
            default                                             => $value,
        };
    }

    protected function isBuiltinType(string $type): bool
    {
        return in_array($type, ['array', 'string', 'int', 'bool', 'float', 'null', 'mixed', 'object', 'callable', 'iterable'], true);
    }

    protected function isDecimalPrimitive(object $obj): bool
    {
        return $this->findFHIRPrimitiveAttribute(get_class($obj))?->primitiveType === 'decimal';
    }
}
