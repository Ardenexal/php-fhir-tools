<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml;

use Ardenexal\FHIRTools\Component\Metadata\UnknownInput;
use Ardenexal\FHIRTools\Component\Metadata\ChoiceGroupItem;
use Ardenexal\FHIRTools\Component\Metadata\Contract\FHIRComplexExtensionInterface;
use Ardenexal\FHIRTools\Component\Metadata\IncompleteComplexExtension;
use Ardenexal\FHIRTools\Component\Metadata\IncompleteComplexExtensionRecorder;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContext;
use Ardenexal\FHIRTools\Component\Metadata\FHIRIGTypeRegistry;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKind;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProvider;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRStructureKindProviderInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRTypeResolverInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRMetadataExtractorInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\PropertyMetadata;
use Ardenexal\FHIRTools\Component\Metadata\Type\PropertyVariantMetadata;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Common\AbstractFHIRNormalizer;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Exception\InvalidArgumentException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * XML normalizer for FHIR complex types (Address, HumanName, etc.).
 *
 * @author Ardenexal
 */
class FHIRComplexTypeXmlNormalizer extends AbstractFHIRNormalizer
{
    /**
     * Context key under which deserializeFromXml stashes the source document element, so the
     * denormalizer can recover document order for transparent xml-choice-group properties (the
     * XmlEncoder-decoded array regroups same-named siblings and loses the interleaving). Each
     * denormalize() consumes the element for its own object and re-resolves the matching child
     * element for every complex child it recurses into (arrays paired by document order), so a
     * choice group nested at any depth still receives its own source element.
     */
    public const SOURCE_ELEMENT_CONTEXT_KEY = '__cda_source_element';

    /**
     * Context key holding the XML default namespace currently in scope — the one an element with no
     * declaration of its own inherits. Threaded down to every child normalize() call so each element
     * can tell whether its own namespace is already in scope or has to be declared.
     *
     * A boolean "am I nested?" flag cannot answer that: `@xmlns` is a default-namespace
     * *redefinition*, so it applies to the element and its whole subtree, and knowing only that an
     * object is nested says nothing about which namespace it is nested in. Absent from the context
     * means no namespace is in scope yet, i.e. this is the document root.
     */
    protected const XML_DEFAULT_NAMESPACE_CONTEXT_KEY = '__cda_default_ns';

    private const string XHTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';

    private readonly XmlEncoder $xmlEncoder;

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
        $this->xmlEncoder = new XmlEncoder();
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

        if (!$this->metadataExtractor->isComplexType($object)) {
            throw new InvalidArgumentException('Object is not a FHIR complex type');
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

        return $this->metadataExtractor->isComplexType($data);
    }

    /**
     * {@inheritDoc}
     */
    public function denormalize(mixed $data, string $type, ?string $format = null, array $context = []): mixed
    {
        // A present-but-empty element (`<code></code>`) is an object with no children, not a missing
        // one. Reading it as such keeps the rest of the document available; ele-1 reports it.
        if (self::isEmptyXmlElement($data)) {
            $data = [];
        }

        if (!is_array($data)) {
            throw new NotNormalizableValueException('Expected array, got ' . gettype($data));
        }

        // Consume the source DOM element (stashed by deserializeFromXml for the root, or threaded in
        // by the parent for a nested object) — it lets a transparent xml-choice-group property
        // recover its document order below. It is unset here so the base context carries no stale
        // element into children; each complex child instead receives its own re-resolved element.
        $sourceElement = null;
        if (isset($context[self::SOURCE_ELEMENT_CONTEXT_KEY]) && $context[self::SOURCE_ELEMENT_CONTEXT_KEY] instanceof \DOMElement) {
            $sourceElement = $context[self::SOURCE_ELEMENT_CONTEXT_KEY];
            unset($context[self::SOURCE_ELEMENT_CONTEXT_KEY]);
        }

        $isExtensionEntry = ($context[self::EXTENSION_LIST_ENTRY_CONTEXT_KEY] ?? false) === true;
        unset($context[self::EXTENSION_LIST_ENTRY_CONTEXT_KEY]);

        $resolvedType = $this->typeResolver->resolveComplexType($data, $context) ?? $type;

        if ($resolvedType !== $type && !is_subclass_of($resolvedType, $type)) {
            $resolvedType = $type;
        }

        if ($this->igTypeRegistry !== null) {
            /** @var class-string $resolvedType */
            $sliceClass = $this->igTypeRegistry->resolveSliceClass($resolvedType, $data);
            if ($sliceClass !== null && is_subclass_of($sliceClass, $resolvedType)) {
                $resolvedType = $sliceClass;
            }
        }

        $incomplete = null;

        try {
            if (is_a($resolvedType, FHIRComplexExtensionInterface::class, true)
                && isset($data['extension'])
            ) {
                $items         = self::xmlExtensionItems($data['extension'], 'extension', $resolvedType);
                $subExtensions = $this->denormalizeExtensionArray($items, 'xml', $context);
                $id            = isset($data['@id']) && is_string($data['@id']) ? $data['@id'] : null;

                $built = $this->buildComplexExtension($resolvedType, $subExtensions, $id);

                if (!$built instanceof IncompleteComplexExtension) {
                    $this->handleUnknownBesideSubExtensions($data, UnknownInput::FORMAT_XML, $built, $context);

                    return $built;
                }

                // The typed class refused these sub-extensions (a required one is absent or has the
                // wrong value type). Read the element as the plain Extension it still is, so the rest
                // of the document is read and validation reports the gap.
                $incomplete   = $built;
                $resolvedType = self::plainExtensionClassOf($resolvedType, $type, $isExtensionEntry, $built);

                // Hand the generic read the sub-extensions already built: denormalizeExtensionArray()
                // passes objects through. Re-reading the raw array would repeat the work at every
                // level of nested incomplete extensions, doubling it per level.
                $data['extension'] = $subExtensions;
            }

            // Instantiate the RESOLVED type, not the declared one. Every gate below asks
            // hasProperty($resolvedType, ...), and writeValue() is a silent no-op when the property
            // is absent from the instance — so building the base class here passes each gate and
            // then discards the value, losing an IG profile's or slice's own properties with no
            // error. declaredKindOf reads only what the class itself declares, matching the
            // getAttributes() call this replaced.
            $isBackboneElement = $this->structureKinds->declaredKindOf($resolvedType) === FHIRStructureKind::BackboneElement;
            $object            = $isBackboneElement
                ? $this->instantiateWithConstructorDefaults($resolvedType)
                : $this->instantiateWithDefaults($resolvedType);

            if ($incomplete !== null) {
                IncompleteComplexExtensionRecorder::record($object, $incomplete);
            }

            $metaMap = $this->getPropertyMetadataMap($object);
            $data    = $this->remapNamespacedElements($data, $metaMap, $object, $sourceElement);

            // CDA narrative is read from the source DOM, not from $data: XmlEncoder's decode
            // regroups same-named siblings and loses their order, which would silently reshuffle a
            // narrative block. The element names handled here are skipped in the loop below.
            $narrativeElements = $this->restoreNarrativeProperties($object, $metaMap, $sourceElement);

            foreach ($data as $elementName => $value) {
                if (isset($narrativeElements[$elementName])) {
                    continue;
                }

                // XmlEncoder attribute keys: @url → url (Extension.url); skip @value and # (XmlEncoder artifacts)
                if (str_starts_with($elementName, '@')) {
                    if ($elementName !== '@value') {
                        $attrName = substr($elementName, 1);
                        if (self::modelAccessor()->hasProperty($resolvedType, $attrName)) {
                            self::modelAccessor()->writeValue(
                                $object,
                                $attrName,
                                $this->denormalizeXmlAttribute(
                                    (string) $value,
                                    // A single-valued open coded property is typed `Enum|string`, a
                                    // union that declaredTypeOf() reports as null; its enum member is
                                    // the target. A list stays `array` and reads its enum from meta.
                                    self::modelAccessor()->declaredTypeOf($resolvedType, $attrName)
                                        ?? (($metaMap[$attrName] ?? null)?->propertyKind === 'openEnum'
                                            ? self::modelAccessor()->declaredClassOf($resolvedType, $attrName)
                                            : null),
                                    $metaMap[$attrName] ?? null,
                                ),
                            );
                        }
                    }
                    continue;
                }

                if (str_starts_with($elementName, '#')) {
                    // Inverse of the xmlText-as-text-content rule (see normalizeForXML): when an
                    // element's character data decodes under '#'/'#text' and the target type carries
                    // a scalar `xmlText` property (ST and its subtypes ED, ADXP, ENXP, …), restore
                    // it. Other '#' artifacts (e.g. empty text on attribute-only elements) are
                    // ignored.
                    if (($elementName === '#' || $elementName === '#text') && is_string($value) && $value !== '') {
                        self::modelAccessor()->writeValue($object, 'xmlText', $value);
                    }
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

                            // A scalar choice variant (boolean, integer, decimal) that carries an
                            // extension never reaches here: denormalizeExtendedXmlScalar() reads it
                            // into its primitive wrapper first (#207). One with neither a value nor an
                            // extension, such as `<valueDecimal id="x"/>`, still arrives as the decoded
                            // array, which raised "Cannot assign array to property" and aborted the
                            // document.
                            //
                            // The placeholder records that the element was *present*, which is the
                            // part invariants read: `Parameters.parameter` inv-1 requires
                            // `value.exists()`, and null would fail it on an instance the reference
                            // validator passes.
                            $denormalizedValue = is_array($rawValue) ? match ($phpType) {
                                'int'   => 0,
                                'float' => 0.0,
                                'bool'  => false,
                                default => '',
                            } : match ($phpType) {
                                'int'   => (int) $rawValue,
                                'float' => (float) $rawValue,
                                'bool'  => filter_var($rawValue, FILTER_VALIDATE_BOOLEAN),
                                default => ($fhirType === 'decimal' || $fhirType === 'http://hl7.org/fhirpath/System.Decimal') && is_numeric($rawValue)
                                    ? (string) $rawValue
                                    : $rawValue,
                            };
                        }

                        self::modelAccessor()->writeValue($object, $propertyName, $denormalizedValue);
                        continue;
                    }
                }

                if (!$hasProperty) {
                    $this->handleUnknownXmlElement($elementName, $value, $object, $context);

                    continue;
                }

                $meta = $metaMap[$elementName] ?? null;

                if ($this->denormalizer !== null) {
                    if (is_array($value) && $meta !== null && $meta->fhirType === 'xhtml') {
                        $xhtmlClass = $this->getFirstNonBuiltinTypeFromProperty($resolvedType, $elementName);
                        if ($xhtmlClass !== null) {
                            // Bare, not defaulted: this instance is handed straight on carrying only
                            // its value, which is what the previous construction did.
                            $xhtmlInstance = self::modelAccessor()->instantiateBare($xhtmlClass);
                            self::modelAccessor()->writeValue(
                                $xhtmlInstance,
                                'value',
                                $this->encodeXhtmlToString($value, 'div'),
                            );
                            $denormalizedValue = $xhtmlInstance;
                        } else {
                            $denormalizedValue = null;
                        }
                    } elseif ($meta !== null && $meta->propertyKind === 'primitive') {
                        $denormalizedValue = $this->denormalizePrimitiveProperty($meta, $resolvedType, $elementName, $value, 'xml', $context, $metaMap);
                    } elseif ($meta !== null && $meta->propertyKind === 'scalar' && $meta->isArray) {
                        $denormalizedValue = $this->denormalizeScalarArrayFromXml($object, $elementName, $meta, $value, $context);
                    } elseif ($meta !== null
                        && ($meta->propertyKind === 'extension' || $meta->propertyKind === 'modifierExtension')
                    ) {
                        $items             = self::xmlExtensionItems($value, $elementName, $resolvedType);
                        $denormalizedValue = $this->denormalizeExtensionArray($items, 'xml', $context);
                    } elseif (is_string($value) && $meta !== null && self::expectsComplexValue($meta)) {
                        // An element whose content is only character data (`<name>Example Clinic</name>`)
                        // decodes to a bare PHP string, so there is no array for the object path to
                        // consume. Left alone it falls through to the builtin branch below and the raw
                        // string is assigned to a complex-typed property — a `list<ON>` holding a
                        // string, which the declaration cannot catch because the property is typed
                        // `array`. Build the object from the source DOM element instead, which is
                        // where the character data still lives in its original form.
                        //
                        // The empty string is included deliberately: `<name/>` and `<name></name>`
                        // are present-but-empty elements, and excluding them left exactly the shape
                        // above — `$organization->name[0]` was a string, so reading `->item` on it
                        // warned and yielded null. They build an ON with no members, because an
                        // empty element has no child nodes for the choice-group read to walk. Note
                        // this is NOT the same as whitespace-only content: `<name> </name>` carries
                        // a text node, which is content when nothing else is in the element, and
                        // still comes back as a one-member group.
                        $denormalizedValue = $this->denormalizeCharacterDataElement(
                            $value,
                            $meta,
                            $resolvedType,
                            $elementName,
                            $sourceElement,
                            $context,
                        );
                    } elseif (is_array($value) && $meta !== null && $meta->phpItemClass !== null) {
                        $phpItemClass = $meta->phpItemClass;
                        $items        = $this->prepareComplexArrayItems($meta, $value);
                        if (is_array($items) && !array_is_list($items)) {
                            $items = [$items];
                        }
                        // Present yet strips to nothing: one occurrence that was empty, not zero.
                        // See self::isEmptyXmlElement().
                        if ($items === []) {
                            $items = [''];
                        }
                        // Pair each decoded item with its source child element (same-named siblings
                        // decode in document order, so index alignment holds) and thread it down, so
                        // a choiceGroup nested inside this array item can recover its order.
                        $sourceChildren    = $sourceElement !== null ? $this->childElementsByLocalName($sourceElement, $elementName) : [];
                        $denormalizedValue = [];
                        $itemIndex         = 0;
                        foreach ((array) $items as $item) {
                            /** @var class-string $phpItemClass */
                            $itemContext = $context;
                            if (isset($sourceChildren[$itemIndex])) {
                                $itemContext[self::SOURCE_ELEMENT_CONTEXT_KEY] = $sourceChildren[$itemIndex];
                            }
                            $itemClass           = $this->resolvePolymorphicItemClass($meta, $sourceChildren[$itemIndex] ?? null) ?? $phpItemClass;
                            $denormalizedValue[] = $this->denormalizer->denormalize($item, $itemClass, 'xml', $itemContext);
                            ++$itemIndex;
                        }
                    } elseif (is_array($value) && $meta !== null && $meta->propertyKind === 'resource') {
                        $resourceElementName = $this->extractResourceElementName($value);
                        if ($resourceElementName !== null) {
                            $resolvedClass = $this->typeResolver->resolveResourceType(['resourceType' => $resourceElementName]);
                            if ($resolvedClass !== null) {
                                $innerData = is_array($value[$resourceElementName] ?? null) ? $value[$resourceElementName] : $value;
                                // Thread the wrapped resource's own element down (`<resource><Patient>`),
                                // so its narrative is read from the source DOM like the root's.
                                $resourceContext = $context;
                                $wrapper         = $sourceElement !== null ? ($this->childElementsByLocalName($sourceElement, $elementName)[0] ?? null) : null;
                                $resourceSource  = $wrapper       !== null ? ($this->childElementsByLocalName($wrapper, $resourceElementName)[0] ?? null) : null;
                                if ($resourceSource !== null) {
                                    $resourceContext[self::SOURCE_ELEMENT_CONTEXT_KEY] = $resourceSource;
                                }
                                $denormalizedValue = $this->denormalizer->denormalize($innerData, $resolvedClass, 'xml', $resourceContext);
                                self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
                                continue;
                            }
                        }
                        $denormalizedValue = null;
                    } else {
                        $propertyType = $this->getPropertyType($resolvedType, $elementName);
                        if ($propertyType !== null && !$this->isBuiltinType($propertyType)) {
                            // Captured before the cardinality guard: that call is impure to PHPStan,
                            // which would otherwise widen $this->denormalizer back to nullable.
                            $denormalizer = $this->denormalizer;
                            // Thread this child's source element down so a choiceGroup nested inside
                            // it can recover its document order.
                            $childContext = $context;
                            $sourceChild  = $sourceElement !== null ? ($this->childElementsByLocalName($sourceElement, $elementName)[0] ?? null) : null;
                            if ($sourceChild !== null) {
                                $childContext[self::SOURCE_ELEMENT_CONTEXT_KEY] = $sourceChild;
                            }
                            self::assertSingleValuedElement($elementName, $value, $resolvedType);
                            $targetType        = $this->resolvePolymorphicItemClass($meta, $sourceChild) ?? $propertyType;
                            $denormalizedValue = $denormalizer->denormalize($value, $targetType, 'xml', $childContext);
                        } else {
                            $this->recordMalformedScalar($object, $elementName, $propertyType, $value, 'xml');
                            $denormalizedValue = $this->unwrapXmlValue($value, $propertyType);
                            if (is_array($denormalizedValue) && isset($denormalizedValue['@value'])) {
                                $denormalizedValue = $denormalizedValue['@value'];
                            }
                        }
                    }
                } else {
                    $denormalizedValue = $this->denormalizeBasicValue($value, 'xml', $context);
                }

                self::modelAccessor()->writeValue($object, $elementName, $denormalizedValue);
            }

            // Transparent xml-choice-group: rebuild the ordered list<ChoiceGroupItem> from the
            // source element's children in document order. The XmlEncoder-decoded $data regrouped
            // same-named siblings and lost the interleaving, so this read replaces it. The source
            // element is the root for a top-level object, or the element threaded in by the parent
            // for a nested one — so this works at any depth.
            if ($sourceElement !== null) {
                foreach ($metaMap as $choicePropertyName => $choiceMeta) {
                    if ($choiceMeta->propertyKind !== 'choiceGroup' || $choiceMeta->variants === null) {
                        continue;
                    }
                    self::modelAccessor()->writeValue(
                        $object,
                        $choicePropertyName,
                        $this->denormalizeChoiceGroup($sourceElement, $choiceMeta->variants, $context),
                    );
                }
            }

            if (!$object instanceof FHIRComplexExtensionInterface
                && $this->structureKinds->isExtensionDefinition($type)
            ) {
                $this->copyTypedExtensionValueBack($object);
            }

            return $object;
        } catch (\ReflectionException $e) {
            throw new NotNormalizableValueException(sprintf('Cannot create instance of class "%s": %s', $resolvedType, $e->getMessage()), 0, $e);
        }
    }

    /**
     * Handle a child element the class has no property for. Logical models override this.
     *
     * @param array<string, mixed> $context
     */
    protected function handleUnknownXmlElement(string $elementName, mixed $value, object $object, array $context): void
    {
        $this->handleUnknownElement($elementName, $value, UnknownInput::FORMAT_XML, $object, $context);
    }

    public function supportsDenormalization(mixed $data, string $type, ?string $format = null, array $context = []): bool
    {
        if ($format !== 'xml') {
            return false;
        }

        // An empty element still claims its complex type: refusing it here left Symfony with no
        // normalizer at all and aborted the whole document. See self::isEmptyXmlElement().
        if (!is_array($data) && !self::isEmptyXmlElement($data)) {
            return false;
        }

        static $cache = [];
        if (array_key_exists($type, $cache)) {
            return $cache[$type];
        }

        try {
            // Walks past any other kind on the way up: a backbone-element ancestor is neither a
            // primitive nor a complex type for this question, and the walk must continue through it.
            $kind = $this->structureKinds->nearestKindAmong(
                $type,
                FHIRStructureKind::PrimitiveType,
                FHIRStructureKind::ComplexType,
            );

            if ($kind !== null) {
                return $cache[$type] = $kind === FHIRStructureKind::ComplexType;
            }

            return $cache[$type] = is_a($type, FHIRComplexExtensionInterface::class, true)
                || $this->structureKinds->isExtensionDefinition($type);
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
    protected function normalizeForXML(object $object, FHIRSerializationContext $fhirContext, array $context): array
    {
        $data              = [];
        /** @var array<string, list<mixed>> $namespacedData Buffered non-default-namespace elements, merged below */
        $namespacedData    = [];
        $metaMap           = $this->getPropertyMetadataMap($object);
        $includeExtensions = $fhirContext->includeExtensions;

        // The namespace in scope on this element, and the one its own un-overridden children belong
        // to. Both are null for standard FHIR, which makes every namespace decision below a no-op.
        $inheritedNamespace = $context[self::XML_DEFAULT_NAMESPACE_CONTEXT_KEY] ?? null;
        $contentNamespace   = $this->contentNamespace($object);

        $propertyNames = self::orderByContentModel(
            self::serializedPropertyNames($object),
            $this->contentModelOrder($object),
        );

        // One read of the instance instead of a reflection lookup per declared property.
        $values = self::modelAccessor()->initializedPublicValues($object);

        foreach ($propertyNames as $propertyName) {
            // Unwritten and explicitly null both read as null, and the skip below catches both.
            $value = $values[$propertyName] ?? null;

            if ($value === null || (is_array($value) && empty($value))) {
                continue;
            }

            if (!$includeExtensions && ($propertyName === 'extension' || $propertyName === 'modifierExtension')) {
                continue;
            }

            $meta   = $metaMap[$propertyName] ?? null;
            $xmlKey = $meta !== null ? ($meta->jsonKey ?? $propertyName) : $propertyName;

            // The namespace this property's element sits in: its own override, else the namespace of
            // the type that declares it, else whatever is already in scope. Threaded down as the
            // scope for everything nested inside that element, so a grandchild whose namespace is
            // already in scope stays silent instead of redundantly re-declaring it.
            //
            // Spelt as a ternary rather than `$meta?->xmlNamespace`: PHPStan reads the map as
            // `array<string, PropertyMetadata>` and so believes the lookup above cannot yield null,
            // which makes it call the nullsafe operator redundant. It is not — a property with no
            // metadata really does land here, which is why every sibling branch guards $meta too.
            $propertyNamespace = $meta !== null ? $meta->xmlNamespace : null;
            $elementNamespace  = $propertyNamespace ?? $contentNamespace ?? $inheritedNamespace;
            $childContext      = $context;
            if ($elementNamespace !== null) {
                $childContext[self::XML_DEFAULT_NAMESPACE_CONTEXT_KEY] = $elementNamespace;
            }

            // CDA text-carrying types (ST and its subtypes ED, ADXP, ENXP, …) hold the element's
            // character data in a scalar property named `xmlText`. It must serialize as the
            // element's text content, NOT as a <xmlText value="…"/> child. Keyed on the convention
            // name (no standard FHIR primitive uses `xmlText` — they use `value`), and only when it
            // is not itself an xmlAttr.
            if ($propertyName === 'xmlText' && is_scalar($value) && ($meta === null || $meta->xmlSerializedName === null)) {
                $data['#'] = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
                continue;
            }

            // Transparent xml-choice-group (FHIR tooling extension xml-choice-group): the property
            // is an ordered list<ChoiceGroupItem> whose heterogeneous children must serialize in
            // true document order, directly under the parent with no wrapper element (e.g. AD:
            // streetAddressLine, city, streetAddressLine). Symfony's XmlEncoder regroups keyed
            // siblings by kind and CDATA-escapes raw strings, so the children are built as a
            // DOMDocumentFragment and injected under the '#' key — XmlEncoder imports a DOMNode
            // verbatim (Encoder/XmlEncoder.php::selectNodeType), preserving order and bypassing
            // escaping, and '#' appends the fragment's children directly to the parent. Root @xmlns
            // and @attributes from M5 are sibling array keys and coexist.
            if ($meta !== null && $meta->propertyKind === 'choiceGroup' && is_array($value)) {
                // The per-child declaration walk below cannot reach these: it skips `#`, and the
                // members are DOM nodes rather than normalized arrays, so no later pass sees them
                // either. The same condition the walk uses is therefore applied here instead — when
                // this type's content namespace is not the one in scope, the members are built with
                // it declared rather than left to inherit an enclosing extension namespace.
                $memberNamespace = ($contentNamespace !== null && $contentNamespace !== $inheritedNamespace)
                    ? $contentNamespace
                    : null;

                $data['#'] = $this->buildChoiceGroupFragment($value, $context, $memberNamespace);
                continue;
            }

            $isChoice = ($meta !== null && $meta->isChoice && !empty($meta->variants))
                        || ($meta === null && $this->isChoiceElement($propertyName));

            if ($isChoice && $meta !== null && !empty($meta->variants)) {
                $choiceMatch = $this->resolveChoiceVariant($value, $meta->variants);
                if ($choiceMatch !== null) {
                    [, $resolvedKey]              = $choiceMatch;
                    $xmlKey                       = $resolvedKey;
                    if ($this->isPrimitiveWithExtensions($value)) {
                        $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $childContext, $includeExtensions);
                        if ($normalizedValue !== null) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    } elseif (is_scalar($value)) {
                        $data[$xmlKey] = $this->wrapScalarForXml($value);
                    } else {
                        $normalizedValue = $this->normalizer !== null
                            ? $this->normalizer->normalize($value, 'xml', $childContext)
                            : $this->normalizeBasicValue($value, 'xml', $childContext);
                        if ($normalizedValue !== null) {
                            $data[$xmlKey] = $normalizedValue;
                        }
                    }
                    continue;
                }
            } elseif ($isChoice) {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'xml', $childContext)
                    : $this->normalizeBasicValue($value, 'xml', $childContext);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
                continue;
            }

            // CDA narrative: the markup is held as a plain string, not an XhtmlPrimitive object, and
            // must emit as element content in the document's own namespace (urn:hl7-org:v3) rather
            // than escaped into a value attribute. `Section.text` is the only xhtml-typed element in
            // the CDA package — it carries `representation: cdaText` upstream, and nothing else does
            // — so the xhtml type alone identifies it and no extra metadata is needed.
            if ($meta !== null && $meta->fhirType === 'xhtml' && is_string($value)) {
                $data[$xmlKey] = ['#' => $this->buildNarrativeFragment($value)];

                continue;
            }

            // Xhtml: XhtmlPrimitive.value is either an array (from XML deserialization) or string (from JSON)
            if ($meta !== null && $meta->fhirType === 'xhtml' && is_object($value)) {
                if (self::modelAccessor()->hasProperty($value, 'value')) {
                    $rawXhtml = self::modelAccessor()->readInitializedValue($value, 'value');
                    if (is_array($rawXhtml)) {
                        $xhtmlArray           = $rawXhtml;
                        $xhtmlArray['@xmlns'] = 'http://www.w3.org/1999/xhtml';
                        $data[$xmlKey]        = $xhtmlArray;
                        continue;
                    } elseif (is_string($rawXhtml)) {
                        $trimmed    = ltrim($rawXhtml);
                        $xhtmlArray = str_starts_with($trimmed, '<')
                            ? ($this->buildFhirNarrativeElement($rawXhtml) ?? $this->decodeXhtmlToArray($rawXhtml))
                            : ['#' => $rawXhtml];
                        $xhtmlArray['@xmlns'] = 'http://www.w3.org/1999/xhtml';
                        $data[$xmlKey]        = $xhtmlArray;
                        continue;
                    }
                }
            }

            // xmlAttr properties emit as XML attributes on the parent element. The value may be a
            // scalar, a backed enum (CDA coded properties - propertyKind 'enum'), or a list of
            // either: V3 SET<cs> attributes such as AD.use carry several codes in one attribute,
            // space-delimited. A value that is none of those yields null here and falls through to
            // the element-emitting branches below, preserving the previous behaviour.
            if ($meta !== null && $meta->xmlSerializedName !== null) {
                $attribute = $this->xmlAttributeValue($value);
                if ($attribute !== null) {
                    $data[$meta->xmlSerializedName] = $attribute;
                    continue;
                }
            }

            // CDA elements in a non-default namespace (sdtc extensions, AU/ADHA extensions): emit
            // under the element's own namespace, stripping the sdtc prefix from the local name
            // where present (e.g. sdtcTelecom -> <telecom xmlns="urn:hl7-org:sdtc">). Inert for
            // standard FHIR, where xmlNamespace is always null.
            if ($meta !== null && $meta->xmlNamespace !== null) {
                $localKey        = $this->cdaLocalElementName($propertyName, $meta);
                $normalizedValue = is_scalar($value)
                    ? $this->wrapScalarForXml($value)
                    : ($this->normalizer !== null
                        ? $this->normalizer->normalize($value, 'xml', $childContext)
                        : $this->normalizeBasicValue($value, 'xml', $childContext));
                $normalizedValue = $this->applyElementNamespace($normalizedValue, $meta->xmlNamespace);
                if ($normalizedValue !== null) {
                    // Buffered rather than written straight in: the stripped local name can equal a
                    // sibling property's element name (Patient.raceCode vs Patient.sdtcRaceCode), and
                    // a keyed write would let whichever property is declared later silently drop the
                    // other. Merged after the loop so the outcome does not depend on declaration
                    // order.
                    //
                    // An array-typed property already normalized to a list of elements; its members
                    // are buffered individually so they stay siblings rather than becoming one
                    // nested list.
                    if (is_array($normalizedValue) && array_is_list($normalizedValue)) {
                        foreach ($normalizedValue as $item) {
                            $namespacedData[$localKey][] = $item;
                        }
                    } else {
                        $namespacedData[$localKey][] = $normalizedValue;
                    }
                    // Reserve this element's position with a null placeholder the fold recognises.
                    // Overwriting an existing PHP array key keeps its original position, so the fold
                    // writes the value back here rather than appending it after every sibling — which
                    // is what put an AU extension element last regardless of its content-model
                    // position. Buffering still owns the collision case.
                    $data[$localKey] ??= null;
                }
                continue;
            }

            // Polymorphic resource: wrap with resource type element name
            if ($meta !== null && $meta->propertyKind === 'resource') {
                $wrapped = $this->normalizePolymorphicResourcesXml($value, $meta, $childContext);
                if ($wrapped !== null) {
                    $data[$xmlKey] = $wrapped;
                }
                continue;
            }

            if (is_array($value) && ($meta?->propertyKind === 'primitive' || $meta?->propertyKind === 'scalar')) {
                $normalizedValue = $this->normalizePrimitiveArrayForXml($value, $childContext, $includeExtensions);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            } elseif ($this->isPrimitiveWithExtensions($value)) {
                $normalizedValue = $this->normalizePrimitiveWithExtensions($value, 'xml', $childContext, $includeExtensions);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            } elseif (is_scalar($value)) {
                $data[$xmlKey] = $this->wrapScalarForXml($value);
            } else {
                $normalizedValue = $this->normalizer !== null
                    ? $this->normalizer->normalize($value, 'xml', $childContext)
                    : $this->normalizeBasicValue($value, 'xml', $childContext);
                if ($normalizedValue !== null) {
                    $data[$xmlKey] = $normalizedValue;
                }
            }
        }

        // This type's namespace is not the one in scope — the element sits inside an sdtc or AU
        // extension element, whose `@xmlns` is a default-namespace redefinition and so covers this
        // whole subtree. Declare it back on each element that carries no namespace of its own, which
        // ends the extension scope exactly where the extension element's content ends.
        //
        // Before the fold, not after: buffered values already carry their property's own `@xmlns`
        // and must keep it, and a reserved slot is still null. Attribute keys (`@…`) and the text or
        // fragment content key (`#`) belong to this element rather than to a child, so both are
        // skipped — only named element keys are children, and every one of them holds an array
        // (scalars arrive wrapped by wrapScalarForXml(), and the only DOMDocumentFragment lives
        // under `#`).
        if ($contentNamespace !== null && $contentNamespace !== $inheritedNamespace) {
            foreach ($data as $key => $value) {
                if ($key === '#' || str_starts_with($key, '@')) {
                    continue;
                }

                $data[$key] = $this->declareMissingElementNamespace($value, $contentNamespace);
            }
        }

        // Fold buffered namespaced elements in. Where the local name is free the value keeps its
        // natural shape; where it collides with an element the loop already emitted, the two become
        // a list — XmlEncoder renders that as repeated siblings and honours the per-item @xmlns, so
        // <raceCode/> and <raceCode xmlns="urn:hl7-org:sdtc"/> both survive as distinct elements.
        foreach ($namespacedData as $localKey => $values) {
            // A reserved slot holds null and is not a sibling value; anything else is a real element
            // the loop emitted under the same local name, which becomes the first of the merged list.
            $reserved = array_key_exists($localKey, $data) && $data[$localKey] === null;
            $existing = (array_key_exists($localKey, $data) && !$reserved) ? [$data[$localKey]] : [];
            $merged   = array_merge($existing, $values);

            $data[$localKey] = count($merged) === 1 ? $merged[0] : $merged;
        }

        return $data;
    }

    /**
     * The type's published content-model order, or an empty list when it declares none.
     *
     * Empty is the answer for standard FHIR: its generated resources and complex types already
     * declare their elements in published order, so reflection order is already right and must not be
     * disturbed. CDA logical models override this — see FHIRLogicalModelXmlNormalizer.
     *
     * @return list<string> property names in published order
     */
    protected function contentModelOrder(object $object): array
    {
        return [];
    }

    /**
     * The XML namespace this type's own elements belong to, or null when the type declares none.
     *
     * Null is the answer for standard FHIR: every element is in the FHIR namespace, which the root
     * declares once and everything below inherits, so there is never a second namespace to
     * distinguish. CDA logical models override this — see FHIRLogicalModelXmlNormalizer.
     *
     * This is the namespace a property inherits when it carries no `xmlNamespace` of its own, and it
     * is deliberately read from the type rather than from whatever is in scope: an element nested
     * inside an extension element still belongs to its own type's namespace, and reading the scope
     * instead is exactly the defect this hook exists to fix.
     *
     * @param object $object the model instance being serialized, whose type carries the declaration
     *
     * @return string|null the type's XML namespace, or null when it declares none
     */
    protected function contentNamespace(object $object): ?string
    {
        return null;
    }

    /**
     * Reorder properties to match a published content model, leaving them untouched when there is no
     * order to apply.
     *
     * Ordering the property list is what makes one change enough: every emit branch in
     * {@see normalizeForXML()} — element, XML attribute, text content, and the wrapper-less
     * choice-group fragment under the `#` key — writes into `$data` in iteration order, so all of them
     * land correctly without knowing that ordering exists.
     *
     * The `#` case is currently untested rather than verified, because nothing exercises it: the only
     * choice-group-bearing CDA types are `AD` and `EN`, both of which extend `ANY` and so have no
     * inherited elements to reorder, and their eight subclasses (`AuAddress`, `PN`, `ON`, …) add no
     * properties of their own. For all ten, this sort is a no-op. A future CDA type that both carries a
     * choice group and inherits elements would be the first real exercise of that interaction.
     *
     * Reflection order cannot serve as the content model. `ReflectionClass::getProperties()` returns a
     * class's own properties first and its ancestors' last, so CDA's `InfrastructureRoot` elements —
     * `realmCode`, `typeId`, `templateId`, which the content model puts first — come last on every act
     * that inherits them. Nor can the class hierarchy: AU's `completionCode` is declared on the child
     * yet belongs mid-sequence in the parent's elements.
     *
     * A property the order does not name keeps its reflection position, after every named one. PHP's
     * sort has been stable since 8.0, so equal ranks preserve that relative order.
     *
     * @param list<string> $names property names in enumeration order
     * @param list<string> $order property names in published order; empty to leave as-is
     *
     * @return list<string> the same names in published order
     */
    private static function orderByContentModel(array $names, array $order): array
    {
        if ($order === []) {
            return $names;
        }

        // Case-sensitive by construction: CDA `Section` declares both an `ID` attribute and an `id`
        // element, and folding case would rank them as one property.
        $rank = array_flip($order);

        usort(
            $names,
            static fn (string $left, string $right): int => ($rank[$left] ?? PHP_INT_MAX) <=> ($rank[$right] ?? PHP_INT_MAX),
        );

        return $names;
    }

    /**
     * Re-key decoded elements that were emitted under a different local name in their own XML
     * namespace, so the existing property loop below can resolve them by property name as usual.
     *
     * normalizeForXML emits an sdtc property under its bare local name (sdtcStatusCode ->
     * <statusCode xmlns="urn:hl7-org:sdtc">), so the decoded key is `statusCode` and never matches
     * the `sdtcStatusCode` property. This is the inverse. Only properties whose emitted local name
     * actually differs from the property name need remapping, which excludes the AU/ADHA extension
     * elements — they emit under their own name and already resolve.
     *
     * Symfony's XmlEncoder decode is namespace-blind: a v3 <raceCode> and an sdtc <raceCode> collapse
     * into one grouped key with no namespace anywhere in the result. The source DOM element is the
     * only place the distinction survives, so it drives the split whenever it is available. Decoded
     * siblings and DOM children are paired by index, which is sound precisely because both sequences
     * are namespace-blind in the same way and both keep document order; a length mismatch means the
     * pairing cannot be trusted, so the entry is left alone rather than guessed at.
     *
     * @param array<array-key, mixed>         $data
     * @param array<string, PropertyMetadata> $metaMap
     * @param object                          $subject The instance being populated, used for property lookup
     *
     * @return array<array-key, mixed>
     */
    private function remapNamespacedElements(array $data, array $metaMap, object $subject, ?\DOMElement $sourceElement): array
    {
        /** @var array<string, list<array{property: string, namespace: string}>> $candidates */
        $candidates = [];
        foreach ($metaMap as $propertyName => $meta) {
            if ($meta->xmlNamespace === null) {
                continue;
            }

            $localName = $this->cdaLocalElementName($propertyName, $meta);
            if ($localName === $propertyName) {
                // Emitted under its own name (AU/ADHA extensions, unprefixed sdtc properties) —
                // the default property-name lookup already resolves it.
                continue;
            }

            $candidates[$localName][] = ['property' => $propertyName, 'namespace' => $meta->xmlNamespace];
        }

        foreach ($candidates as $localName => $matches) {
            if (!array_key_exists($localName, $data)) {
                continue;
            }

            $collides = self::modelAccessor()->hasProperty($subject, $localName);

            if ($sourceElement === null) {
                // No DOM to disambiguate with. A single unambiguous candidate can still be re-keyed
                // blindly; a collision cannot, so it keeps the previous behaviour.
                if (!$collides && count($matches) === 1) {
                    $data[$matches[0]['property']] = $data[$localName];
                    unset($data[$localName]);
                }

                continue;
            }

            $decoded     = $data[$localName];
            $items       = is_array($decoded) && array_is_list($decoded) ? $decoded : [$decoded];
            $domChildren = $this->childElementsByLocalName($sourceElement, $localName);

            if (count($domChildren) !== count($items)) {
                continue;
            }

            /** @var array<string, list<mixed>> $buckets */
            $buckets = [];
            foreach ($items as $index => $item) {
                $namespace = $domChildren[$index]->namespaceURI;
                $target    = $localName;

                foreach ($matches as $match) {
                    if ($match['namespace'] === $namespace) {
                        $target = $match['property'];
                        break;
                    }
                }

                $buckets[$target][] = $item;
            }

            unset($data[$localName]);
            foreach ($buckets as $property => $values) {
                // A lone element decodes to a bare map rather than a list; hand the loop the same
                // shape it would have seen had the element not needed remapping.
                $data[$property] = count($values) === 1 ? $values[0] : $values;
            }
        }

        return $data;
    }

    /**
     * Render an xmlAttr property value as an XML attribute string, or null when it is not
     * representable as one (the caller then falls through to the element-emitting branches).
     *
     * A list renders as its space-delimited members, which is the V3 SET<cs> attribute form used by
     * CDA properties such as AD.use, EN.use, ENXP.qualifier and TEL.use. An empty list yields null
     * rather than an empty attribute; callers skip empty arrays before reaching here, so this is
     * defence in depth.
     */
    private function xmlAttributeValue(mixed $value): ?string
    {
        if (!is_array($value)) {
            return $this->xmlAttributeScalar($value);
        }

        $parts = [];
        foreach ($value as $item) {
            $rendered = $this->xmlAttributeScalar($item);
            if ($rendered === null) {
                // A non-representable member disqualifies the whole attribute rather than silently
                // emitting a partial code list.
                return null;
            }
            $parts[] = $rendered;
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * Render one xmlAttr member. Backed enums (CDA coded properties) contribute their backing code;
     * a bare enum object would otherwise reach the generic normalizer chain, which has no enum
     * normalizer and throws.
     */
    private function xmlAttributeScalar(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            return (string) $value->value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : null;
    }

    /**
     * Coerce a decoded XML attribute string to the target property's declared type.
     *
     * Only enum-typed and array-typed properties need conversion; every other property keeps the
     * historical plain-string assignment, so FHIR R4/R4B/R5 attribute handling is untouched - no
     * generated FHIR property is enum- or array-typed on an xmlAttr, CDA is the only consumer.
     *
     * An `openEnum` property (a coded element a CDA profile rebinds more widely than its parent)
     * keeps a code its enum lacks as the bare string instead of rejecting it.
     */
    private function denormalizeXmlAttribute(string $value, ?string $typeName, ?PropertyMetadata $meta): mixed
    {
        $open = $meta?->propertyKind === 'openEnum';

        if ($typeName === 'array') {
            $codes     = preg_split('/\s+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
            $codes     = $codes === false ? [] : $codes;
            $itemClass = $meta?->phpItemClass !== null ? ltrim($meta->phpItemClass, '\\') : null;

            if ($itemClass !== null && is_a($itemClass, \BackedEnum::class, true)) {
                /** @var class-string<\BackedEnum> $itemClass */
                return array_map(fn (string $code): \BackedEnum|string => $open ? ($itemClass::tryFrom($code) ?? $code) : $this->enumCase($itemClass, $code), $codes);
            }

            return $codes;
        }

        if ($typeName !== null && is_a($typeName, \BackedEnum::class, true)) {
            /** @var class-string<\BackedEnum> $typeName */
            return $open ? ($typeName::tryFrom($value) ?? $value) : $this->enumCase($typeName, $value);
        }

        return $value;
    }

    /**
     * Resolve one code to its enum case.
     *
     * An unrecognised code throws rather than yielding null: the property cannot represent the
     * value, so a silent null would drop clinical data with no signal. The message names both the
     * code and the enum so a gap between a published CDA document and the generated ValueSet enum
     * is diagnosable at the point of failure.
     *
     * @param class-string<\BackedEnum> $enumClass
     *
     * @throws NotNormalizableValueException When the code is absent from the enum
     */
    private function enumCase(string $enumClass, string $code): \BackedEnum
    {
        $case = $enumClass::tryFrom($code);

        if ($case === null) {
            throw new NotNormalizableValueException(sprintf('Value "%s" is not a valid case of enum "%s".', $code, $enumClass));
        }

        return $case;
    }

    /**
     * Resolve the local XML element name for a namespaced CDA property. An explicit jsonKey wins;
     * otherwise an sdtc-prefixed property name is stripped to its bare local name (sdtcTelecom ->
     * telecom). AU/ADHA extension elements keep their property name.
     */
    private function cdaLocalElementName(string $propertyName, PropertyMetadata $meta): string
    {
        if ($meta->jsonKey !== null) {
            return $meta->jsonKey;
        }

        if (str_starts_with($propertyName, 'sdtc') && strlen($propertyName) > 4) {
            return lcfirst(substr($propertyName, 4));
        }

        return $propertyName;
    }

    /**
     * Declare an element's XML namespace by injecting an @xmlns key. For a list of elements the
     * namespace is applied to each item. Callers wrap scalar values with wrapScalarForXml() first,
     * so the input is always an array (single element or list) on the namespaced path.
     */
    private function applyElementNamespace(mixed $normalized, string $namespace): mixed
    {
        if (is_array($normalized)) {
            if (array_is_list($normalized)) {
                return array_map(fn (mixed $item): mixed => $this->applyElementNamespace($item, $namespace), $normalized);
            }

            $normalized['@xmlns'] = $namespace;
        }

        return $normalized;
    }

    /**
     * Declare an element's XML namespace only where the element has not already declared one.
     *
     * The counterpart to {@see applyElementNamespace()}, which asserts a property's declared
     * namespace over whatever the value carried. Here the value's own declaration wins, because this
     * is applied in bulk to every child of a type whose namespace differs from the scope in force,
     * and a bulk overwrite is the wrong default when a child may have been placed deliberately.
     *
     * No current model reaches that case — the only children that arrive pre-namespaced are FHIR
     * xhtml properties, and FHIR types declare no content namespace, so the bulk walk never runs on
     * them. The guard is here because the failure it prevents is silent: an element moved out of its
     * namespace still serializes, still round-trips, and still matches on `local-name()`.
     *
     * @param mixed  $normalized a normalized element, a list of them, or a value that is neither
     * @param string $namespace  the namespace to declare where none is present
     *
     * @return mixed the input with `@xmlns` filled in wherever it was missing
     */
    private function declareMissingElementNamespace(mixed $normalized, string $namespace): mixed
    {
        if (!is_array($normalized)) {
            return $normalized;
        }

        // An empty array is one childless element, not an empty list of them — `array_is_list([])`
        // cannot tell the two apart and answers true, so without this the list branch below walks it
        // for members, finds none, and returns it exactly as it arrived. That is a silent miss: an
        // unpopulated CDA child such as `<name/>` keeps the extension namespace while its populated
        // sibling is declared correctly, so whether the bug appears depends on the instance data.
        if ($normalized === []) {
            return ['@xmlns' => $namespace];
        }

        if (array_is_list($normalized)) {
            return array_map(
                fn (mixed $item): mixed => $this->declareMissingElementNamespace($item, $namespace),
                $normalized,
            );
        }

        if (!array_key_exists('@xmlns', $normalized)) {
            $normalized['@xmlns'] = $namespace;
        }

        return $normalized;
    }

    /**
     * Set every string-typed xhtml property on a freshly denormalized object from its element in the
     * source DOM, and return the element names consumed so the caller can skip them.
     *
     * Reading from the DOM rather than the decoded array is not an optimisation: XmlEncoder's decode
     * regroups same-named siblings, so `<p/><table/><p/>` arrives as a two-element `p` plus a
     * `table` with the interleaving lost. A narrative reshuffled that way would still be
     * well-formed, which is exactly why it has to be read in document order instead.
     *
     * @param array<string, PropertyMetadata> $metaMap
     *
     * @return array<string, true> element names whose value has been consumed here
     */
    private function restoreNarrativeProperties(object $object, array $metaMap, ?\DOMElement $sourceElement): array
    {
        if ($sourceElement === null) {
            return [];
        }

        $consumed = [];
        foreach ($metaMap as $propertyName => $meta) {
            if ($meta->fhirType !== 'xhtml') {
                continue;
            }

            $elementName = $this->cdaLocalElementName($propertyName, $meta);

            // declaredTypeOf answers null for an absent property and the bare name for a nullable
            // one, so this single test covers both halves of what the handle checked.
            if (self::modelAccessor()->declaredTypeOf($object, $propertyName) === 'string') {
                $children = $this->childElementsByLocalName($sourceElement, $elementName);
                if ($children === []) {
                    continue;
                }

                self::modelAccessor()->writeValue($object, $propertyName, $this->narrativeMarkupFrom($children[0]));
                $consumed[$elementName] = true;

                continue;
            }

            // FHIR `Narrative.div`: the generated xhtml primitive holds the whole div as a string.
            $xhtmlClass = $this->getFirstNonBuiltinTypeFromProperty($object, $propertyName);
            if ($xhtmlClass === null) {
                continue;
            }

            $children = $this->childElementsByLocalName($sourceElement, $elementName);
            if ($children === []) {
                continue;
            }

            // Bare, not defaulted: the instance carries only its value, as the decoded-array path does.
            $xhtml = self::modelAccessor()->instantiateBare($xhtmlClass);
            self::modelAccessor()->writeValue($xhtml, 'value', $this->fhirNarrativeMarkupFrom($children[0]));
            self::modelAccessor()->writeValue($object, $propertyName, $xhtml);
            $consumed[$elementName] = true;
        }

        return $consumed;
    }

    /**
     * Serialize an element's children back to a markup string, dropping the namespace declarations
     * the parser resolved onto them.
     *
     * The inherited default namespace is deliberately not written back: it was never in the string
     * the caller supplied, it is re-established on emit by the document root, and repeating it on
     * every node would grow the markup on each round trip. Elements are rebuilt rather than
     * string-edited so nothing depends on matching a namespace declaration by pattern.
     */
    private function narrativeMarkupFrom(\DOMElement $element): string
    {
        $target = new \DOMDocument();
        $markup = '';

        foreach ($element->childNodes as $child) {
            $copy = $this->copyWithoutNamespaces($child, $target);
            if ($copy === null) {
                continue;
            }
            $markup .= (string) $target->saveXML($copy);
        }

        return $markup;
    }

    /**
     * Serialize a FHIR `Narrative.div` element, wrapper included, writing a namespace only where an
     * element's differs from its parent's.
     *
     * A narrative wholly in the XHTML namespace is written bare, as the decoded-array path always
     * wrote it: the namespace is re-declared on emit. An element in any other namespace keeps it,
     * because that is a validation finding (`Wrong namespace on the XHTML`) and dropping it would turn
     * a broken narrative into a correct one. The FHIR namespace a div inherits when it declares none is
     * kept for the same reason.
     */
    private function fhirNarrativeMarkupFrom(\DOMElement $div): string
    {
        $target = new \DOMDocument();
        $copy   = $this->copyFhirNarrativeNode($div, $target, true, self::XHTML_NAMESPACE);

        return $copy === null ? '' : (string) $target->saveXML($copy);
    }

    /**
     * Recursively copy a FHIR narrative node. Unlike {@see copyWithoutNamespaces()}, namespaced
     * attributes such as `xml:lang` are kept: they are legitimate in FHIR narrative, and the
     * decoded-array path kept them too.
     *
     * Reading ({@see fhirNarrativeMarkupFrom()}) keeps a namespace wherever it differs from the one
     * in scope, so an XHTML child of a wrong-namespace div stays XHTML instead of inheriting the
     * parent's. Writing ({@see buildFhirNarrativeElement()}) drops every namespace: the div is
     * declared XHTML on emit, so a narrative is always written in the namespace FHIR requires,
     * as it was before.
     *
     * @param bool   $keepNamespaces whether to keep namespaces that differ from the one in scope
     * @param string $inScope        the default namespace this node's parent establishes
     */
    private function copyFhirNarrativeNode(\DOMNode $node, \DOMDocument $target, bool $keepNamespaces, string $inScope): ?\DOMNode
    {
        if ($node instanceof \DOMText) {
            return $target->createTextNode($node->nodeValue ?? '');
        }

        if (!$node instanceof \DOMElement || $node->localName === null) {
            return null;
        }

        // An element in no namespace at all is treated as XHTML: absence is not a wrong namespace.
        $namespace = $node->namespaceURI ?? self::XHTML_NAMESPACE;
        $copy      = !$keepNamespaces || $namespace === $inScope
            ? $target->createElement($node->localName)
            : $target->createElementNS($namespace, $node->localName);

        foreach ($node->attributes as $attribute) {
            if ($attribute->localName === null) {
                continue;
            }

            if ($attribute->namespaceURI === null) {
                $copy->setAttribute($attribute->localName, $attribute->value);
            } else {
                $copy->setAttributeNS($attribute->namespaceURI, $attribute->nodeName, $attribute->value);
            }
        }

        foreach ($node->childNodes as $child) {
            $childCopy = $this->copyFhirNarrativeNode($child, $target, $keepNamespaces, $namespace);
            if ($childCopy !== null) {
                $copy->appendChild($childCopy);
            }
        }

        return $copy;
    }

    /**
     * Recursively copy a narrative node into another document with no namespace bound to any
     * element or attribute. Comments and processing instructions are dropped; text is preserved as
     * text, CDATA sections included — DOMCdataSection extends DOMText, so they take the same branch.
     */
    private function copyWithoutNamespaces(\DOMNode $node, \DOMDocument $target): ?\DOMNode
    {
        if ($node instanceof \DOMText) {
            return $target->createTextNode($node->nodeValue ?? '');
        }

        // A null localName means the node carries no element name to copy (DOM allows it on nodes
        // that are not named elements), so there is nothing to rebuild.
        if (!$node instanceof \DOMElement || $node->localName === null) {
            return null;
        }

        $copy = $target->createElement($node->localName);
        foreach ($node->attributes as $attribute) {
            // Namespaced attributes are dropped along with the namespaces themselves; an attribute
            // with no local name cannot be re-created.
            if ($attribute->namespaceURI !== null || $attribute->localName === null) {
                continue;
            }

            $copy->setAttribute($attribute->localName, $attribute->value);
        }

        foreach ($node->childNodes as $child) {
            $childCopy = $this->copyWithoutNamespaces($child, $target);
            if ($childCopy !== null) {
                $copy->appendChild($childCopy);
            }
        }

        return $copy;
    }

    /**
     * Build a CDA narrative block as a DOMDocumentFragment, to be injected under the '#' key so
     * XmlEncoder emits it verbatim as element content.
     *
     * The narrative is a StrucDoc markup tree — paragraphs, lists, tables — that this library keeps
     * as a plain string on the model rather than as a generated class hierarchy (`hl7.cda.uv.core`
     * publishes no StrucDoc StructureDefinition, so there is nothing to generate from, and callers
     * overwhelmingly already hold the markup as text). Storing a string does not mean emitting one:
     * CDA requires real child elements here, so the string is parsed on the way out.
     *
     * A fragment rather than a decoded array because XmlEncoder's decode regroups same-named
     * siblings and destroys interleaved document order — fatal for narrative, where
     * `<p>/<table>/<p>` must stay in that order. Children are created WITHOUT an explicit namespace
     * so they inherit the in-scope default (urn:hl7-org:v3 declared on the CDA root), matching
     * published CDA; createElementNS() would make libxml re-declare xmlns on every child.
     *
     * Markup that will not parse, and plain text with no markup at all, both become text content:
     * a narrative is author-supplied and must never be able to break document serialization.
     */
    private function buildNarrativeFragment(string $narrative): \DOMDocumentFragment
    {
        $document = new \DOMDocument();
        $fragment = $document->createDocumentFragment();

        if (ltrim($narrative) === '' || !str_contains($narrative, '<')) {
            $fragment->appendChild($document->createTextNode($narrative));

            return $fragment;
        }

        // Parse under a throwaway root so multiple top-level nodes are allowed, with entity loading
        // disabled and errors captured rather than raised.
        $source   = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $parsed   = $source->loadXML(
            '<narrative>' . $narrative . '</narrative>',
            \LIBXML_NONET | \LIBXML_NOENT,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$parsed || $source->documentElement === null) {
            $fragment->appendChild($document->createTextNode($narrative));

            return $fragment;
        }

        foreach ($source->documentElement->childNodes as $child) {
            $fragment->appendChild($document->importNode($child, true));
        }

        return $fragment;
    }

    /**
     * Build a FHIR `Narrative.div` for XmlEncoder: the div's own attributes as `@` keys and its
     * content as a DOMDocumentFragment under `#`, so mixed text and same-named siblings are emitted
     * in document order. Decoding the markup into an XmlEncoder array instead regrouped `<p>`
     * siblings and moved an element's text after its child elements.
     *
     * Children are copied through {@see copyFhirNarrativeNode()} with every namespace dropped, so
     * they inherit the XHTML `xmlns` the caller declares on the div.
     *
     * @return array<string, mixed>|null null when the markup does not parse as a single element, so
     *                                   the caller can fall back to the decoded-array path
     */
    private function buildFhirNarrativeElement(string $markup): ?array
    {
        $source   = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $parsed   = $source->loadXML($markup, \LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $source->documentElement;
        if (!$parsed || $root === null) {
            return null;
        }

        $target   = new \DOMDocument();
        $fragment = $target->createDocumentFragment();
        foreach ($root->childNodes as $child) {
            $copy = $this->copyFhirNarrativeNode($child, $target, false, self::XHTML_NAMESPACE);
            if ($copy !== null) {
                $fragment->appendChild($copy);
            }
        }

        $element = [];
        foreach ($root->attributes as $attribute) {
            $element['@' . $attribute->nodeName] = $attribute->value;
        }
        // An empty fragment cannot be appended, so a childless div keeps only its attributes.
        if ($fragment->hasChildNodes()) {
            $element['#'] = $fragment;
        }

        return $element;
    }

    /**
     * Build the ordered children of a transparent xml-choice-group as a DOMDocumentFragment, to be
     * injected under the '#' key so XmlEncoder emits them verbatim and in document order. Each
     * ChoiceGroupItem becomes <{elementName}>{normalized value}</{elementName}>: a string value is
     * the element's text content; an object value is normalized through the serializer and built
     * into the element via buildDomFromArray (attributes + text content + any child elements),
     * interleaved with the other items in list order.
     *
     * These groups are mixed element-and-text, so an item named ChoiceGroupItem::TEXT_ELEMENT_NAME
     * is appended as a bare text node instead of an element — the text half of the content model
     * (CDA `<name>Example Clinic</name>`). It goes into this same fragment, so text and elements
     * interleave in list order and both survive; a scalar property alongside the group could not do
     * that, because the '#' key it would write is the one this fragment already occupies.
     *
     * Children are created WITHOUT an explicit namespace so that, once XmlEncoder imports the
     * fragment, they inherit the in-scope default namespace (e.g. urn:hl7-org:v3 declared on the
     * CDA root) — matching published CDA. Creating them with createElementNS() instead makes libxml
     * redundantly re-declare xmlns on every child once the element is nested (the nested parent does
     * not re-declare the namespace), breaking byte-level round-trips.
     *
     * $namespace is the exception to that, and non-null only where inheriting is the wrong answer:
     * the element these members are appended into was placed in an extension namespace by the
     * property that named it, while the members belong to this type's own content model. Inheritance
     * cannot express that, and the per-child declaration walk in normalizeForXML() cannot reach a
     * DOM node, so declaring here is the only place it can be said. The re-declaration the paragraph
     * above avoids is then the required output rather than noise.
     *
     * @param array<int, mixed>    $items     The choiceGroup property value (a list of ChoiceGroupItem)
     * @param array<string, mixed> $context   Serialization context for normalizing object values
     * @param string|null          $namespace Namespace to declare on the members, or null to inherit
     *
     * @return \DOMDocumentFragment the group's members in list order, ready to inject under '#'
     */
    private function buildChoiceGroupFragment(array $items, array $context, ?string $namespace = null): \DOMDocumentFragment
    {
        $document = new \DOMDocument();
        $fragment = $document->createDocumentFragment();

        foreach ($items as $item) {
            if (!$item instanceof ChoiceGroupItem) {
                continue;
            }

            $value = $item->value;

            if ($item->elementName === ChoiceGroupItem::TEXT_ELEMENT_NAME && is_string($value)) {
                if ($value !== '') {
                    $fragment->appendChild($document->createTextNode($value));
                }

                continue;
            }

            $element = $document->createElement($item->elementName);

            // A literal xmlns attribute rather than createElementNS(), which is the mechanism used
            // everywhere else here (`@xmlns` array keys, and setAttribute in buildDomFromArray). A
            // real DOM namespace node loses to it: libxml has to reconcile the node against the
            // extension namespace already on the element this fragment is imported into, and
            // resolves the clash by inventing a prefix — `<default:streetAddressLine …>`, the right
            // namespace on a document nothing published looks like. Only the member element needs
            // it; everything under it inherits, which is why fillChoiceGroupElement() is unchanged.
            if ($namespace !== null) {
                $element->setAttribute('xmlns', $namespace);
            }

            $this->fillChoiceGroupElement($document, $element, $value, $context);
            $fragment->appendChild($element);
        }

        return $fragment;
    }

    /**
     * Populate one element member of a choice-group fragment: a string value becomes the element's
     * text content; an object value is normalized through the serializer and built out via
     * buildDomFromArray (attributes + text content + any child elements).
     *
     * @param \DOMDocument         $document The fragment's owner document, used to create nodes
     * @param \DOMElement          $element  The member element to populate, already named
     * @param object|string        $value    The ChoiceGroupItem's value
     * @param array<string, mixed> $context  Serialization context for normalizing object values
     *
     * @return void The element is populated in place
     */
    private function fillChoiceGroupElement(
        \DOMDocument $document,
        \DOMElement $element,
        object|string $value,
        array $context,
    ): void {
        if (is_string($value)) {
            if ($value !== '') {
                $element->appendChild($document->createTextNode($value));
            }

            return;
        }

        $normalized = $this->normalizer !== null
            ? $this->normalizer->normalize($value, 'xml', $context)
            : $this->normalizeBasicValue($value, 'xml', $context);

        if (is_array($normalized)) {
            $this->buildDomFromArray($document, $element, $normalized);
        } elseif (is_scalar($normalized)) {
            $element->appendChild($document->createTextNode((string) $normalized));
        }
    }

    /**
     * Rebuild a transparent xml-choice-group property from the parent's source DOM element: walk its
     * child elements in document order and, for each whose local name matches a variant, append a
     * ChoiceGroupItem with the value denormalized to that variant's phpType. All element names map
     * to the one list property and append (no key-based dispatch) — this is the ordered read the
     * XmlEncoder-decoded array cannot provide.
     *
     * Inverse of the text half of the mixed content model (see buildChoiceGroupFragment): character
     * data between the element members becomes a ChoiceGroupItem::TEXT_ELEMENT_NAME item, so
     * `<name>Example Clinic</name>` reads back as text rather than as an empty name. Text is read
     * straight off the DOM node here and does NOT go through denormalizeChoiceGroupValue — that
     * method's builtin branch handles an element-wrapped string variant, which is a different case.
     *
     * @param list<PropertyVariantMetadata> $variants
     * @param array<string, mixed>          $context
     *
     * @return list<ChoiceGroupItem>
     */
    private function denormalizeChoiceGroup(\DOMElement $element, array $variants, array $context): array
    {
        $variantByName = [];
        foreach ($variants as $variant) {
            $variantByName[$variant->jsonKey] = $variant;
        }

        $textIsAllowed = isset($variantByName[ChoiceGroupItem::TEXT_ELEMENT_NAME]);
        $hasElements   = $this->hasChildElement($element);

        $items = [];
        foreach ($element->childNodes as $child) {
            // \DOMCdataSection extends \DOMText, so CDATA sections are covered here too.
            if ($child instanceof \DOMText) {
                $text = $child->data;
                // Whitespace separating element members is XML layout, not content: keeping it would
                // turn a pretty-printed `<name>` into text/given/text/family/text. Whitespace is
                // preserved when it is the element's ONLY content, where it cannot be layout.
                if (!$textIsAllowed || $text === '' || ($hasElements && trim($text) === '')) {
                    continue;
                }

                $items[] = ChoiceGroupItem::text($text);

                continue;
            }

            if (!$child instanceof \DOMElement) {
                continue;
            }

            $localName = $child->localName;
            $variant   = $localName !== null ? ($variantByName[$localName] ?? null) : null;
            if ($localName === null || $variant === null) {
                continue;
            }

            $items[] = new ChoiceGroupItem($localName, $this->denormalizeChoiceGroupValue($child, $variant, $context));
        }

        return $items;
    }

    /**
     * Build a complex-typed property from an element whose content was only character data.
     *
     * The decoded value is a bare string, so the object is denormalized from the text-content array
     * shape instead, with the element's own source DOM node threaded down. That node is what lets
     * the target recover the text: a type with a scalar `xmlText` property picks it up from the '#'
     * key, and a type whose content is a choice group rebuilds an ordered list carrying a
     * ChoiceGroupItem::TEXT_ELEMENT_NAME member (CDA `<name>Example Clinic</name>` -> an ON holding
     * one text member).
     *
     * @param string               $value         The element's character data
     * @param PropertyMetadata     $meta          Declared metadata for the property being filled
     * @param object|string        $owner         Instance or class name owning the property
     * @param string               $propertyName  Property being filled, and the local XML name to
     *                                            re-find the source child by -- the caller resolves
     *                                            both from one decoded key, so they are one value
     * @param \DOMElement|null     $sourceElement The parent's source element, when one was threaded in
     * @param array<string, mixed> $context       Denormalization context
     *
     * @return object|list<object>|null The datatype object, wrapped in a list for a repeating property
     */
    private function denormalizeCharacterDataElement(
        string $value,
        PropertyMetadata $meta,
        object|string $owner,
        string $propertyName,
        ?\DOMElement $sourceElement,
        array $context,
    ): object|array|null {
        $targetClass = $meta->phpItemClass ?? $this->getPropertyType($owner, $propertyName);
        if ($targetClass === null || $this->isBuiltinType($targetClass) || $this->denormalizer === null) {
            return null;
        }

        $sourceChild = $sourceElement !== null
            ? ($this->childElementsByLocalName($sourceElement, $propertyName)[0] ?? null)
            : null;
        if ($sourceChild !== null) {
            $context[self::SOURCE_ELEMENT_CONTEXT_KEY] = $sourceChild;
        }

        /** @var class-string $targetClass guarded by the isBuiltinType check above */
        $denormalized = $this->denormalizer->denormalize(['#' => $value], $targetClass, 'xml', $context);
        if (!is_object($denormalized)) {
            return null;
        }

        return $meta->isArray ? [$denormalized] : $denormalized;
    }

    /**
     * True when a property's declared metadata targets a datatype object rather than a raw scalar,
     * so an element that decoded to a bare string still has to be built into an object.
     *
     * `phpItemClass` covers a repeating complex property (`list<ON>`); `propertyKind: 'complex'`
     * covers a single-valued one. Primitives are excluded deliberately — they are handled by
     * denormalizePrimitiveProperty above and already carry their own text-content inverse.
     *
     * @param PropertyMetadata $meta The property's declared metadata
     *
     * @return bool Whether the decoded string needs re-shaping into a text-content array
     */
    /**
     * Reshape a repeating complex property's decoded value into its items.
     *
     * Defaults to the shared unwrap, which strips every `#`-prefixed key — comments, CDATA markers and
     * the text-content key alike. That is right for FHIR, where no repeating complex element carries
     * text of its own, and the CDA normalizer overrides it for the case where one can.
     *
     * @param PropertyMetadata|null $meta  Metadata for the property being filled, when known
     * @param mixed                 $value The property's decoded value
     *
     * @return mixed The items to denormalize, one per occurrence
     */
    protected function prepareComplexArrayItems(?PropertyMetadata $meta, mixed $value): mixed
    {
        return $this->unwrapXmlValue($value, 'array');
    }

    /**
     * The concrete class an element's content should deserialize into, when the declared type is not it.
     *
     * A no-op here: FHIR encodes a polymorphic type in the element NAME (`valueString`), so the declared
     * property type is already concrete and returning null keeps it. CDA is the opposite — the element
     * name is fixed and an `xsi:type` attribute names the datatype — so the CDA normalizer overrides
     * this. An extension point rather than an inline branch, so a CDA-only question stays out of the
     * shared FHIR path.
     *
     * @param PropertyMetadata|null $meta   Metadata for the property being filled, when known
     * @param \DOMElement|null      $source This element in the source document, when one was threaded down
     *
     * @return string|null A class to use instead of the declared type, or null to keep the declared one
     */
    protected function resolvePolymorphicItemClass(?PropertyMetadata $meta, ?\DOMElement $source): ?string
    {
        return null;
    }

    private static function expectsComplexValue(PropertyMetadata $meta): bool
    {
        return $meta->phpItemClass !== null
            || $meta->propertyKind === 'complex'
            || $meta->propertyKind === 'polymorphic';
    }

    /**
     * True when the element has at least one child element, i.e. its content is element-bearing and
     * any whitespace-only text between those children is layout rather than content.
     *
     * @param \DOMElement $element The choice-group parent whose children are being classified
     *
     * @return bool Whether any direct child is an element
     */
    private function hasChildElement(\DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof \DOMElement) {
                return true;
            }
        }

        return false;
    }

    /**
     * Denormalize a single choice-group child element to its variant value: a builtin variant
     * yields the element's text content; a class variant decodes the element and denormalizes it to
     * the variant phpType (e.g. ADXP), reusing the standard XML denormalization — including the
     * xmlText and @attribute inverses.
     *
     * @param array<string, mixed> $context
     */
    private function denormalizeChoiceGroupValue(\DOMElement $child, PropertyVariantMetadata $variant, array $context): object|string
    {
        if ($variant->isBuiltin) {
            return $child->textContent;
        }

        $xml     = $child->ownerDocument?->saveXML($child);
        $decoded = is_string($xml) ? $this->xmlEncoder->decode($xml, 'xml') : null;

        // An element carrying no attributes and only text decodes to a bare string rather than an
        // array — and that is the shape published CDA uses for every name and address part
        // (`<family>Clinic</family>`). Returning the text here left the member a raw string while
        // its variant declares a datatype class, so `$item->value->xmlText` warned and yielded
        // null. Reshape it into the text-content form the target already reads, which is the same
        // inverse denormalizeCharacterDataElement applies one level up. The string is still the
        // fallback below when this does not produce an object.
        if (!is_array($decoded)) {
            $decoded = ['#' => $child->textContent];
        }

        /** @var class-string $phpType */
        $phpType = $variant->phpType;
        if ($this->denormalizer !== null) {
            $value = $this->denormalizer->denormalize($decoded, $phpType, 'xml', $context);
            if (is_object($value)) {
                return $value;
            }
        }

        return $child->textContent;
    }

    /**
     * Direct child elements of $parent with the given local name, in document order. Used to
     * re-resolve the source DOM element for each complex child during denormalization, so the
     * choice-group document-order read keeps working at any nesting depth.
     *
     * @return list<\DOMElement>
     */
    private function childElementsByLocalName(\DOMElement $parent, string $localName): array
    {
        $matches = [];
        foreach ($parent->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $localName) {
                $matches[] = $child;
            }
        }

        return $matches;
    }

    /**
     * Encode an XmlEncoder-decoded XHTML array back to an XML string using DOMDocument.
     *
     * @param array<string, mixed> $data
     */
    private function encodeXhtmlToString(array $data, string $elementName): string
    {
        $dom  = new \DOMDocument('1.0', 'UTF-8');
        $root = $dom->createElement($elementName);
        $dom->appendChild($root);
        $this->buildDomFromArray($dom, $root, $data);

        return $dom->saveXML($root) ?: '';
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function buildDomFromArray(\DOMDocument $dom, \DOMElement $parent, array $data): void
    {
        foreach ($data as $key => $value) {
            if (is_int($key)) {
                continue;
            }

            if (str_starts_with($key, '#') && $key !== '#' && $key !== '#text') {
                continue;
            }

            if (str_starts_with($key, '@')) {
                $parent->setAttribute(substr($key, 1), (string) $value);
            } elseif ($key === '#' || $key === '#text') {
                if (is_array($value)) {
                    foreach ($value as $textItem) {
                        if ($textItem !== '' && $textItem !== null) {
                            $parent->appendChild($dom->createTextNode((string) $textItem));
                        }
                    }
                } elseif ($value !== '' && $value !== null) {
                    $parent->appendChild($dom->createTextNode((string) $value));
                }
            } elseif (is_array($value) && array_is_list($value)) {
                foreach ($value as $item) {
                    $child = $dom->createElement($key);
                    $parent->appendChild($child);
                    if (is_array($item)) {
                        $this->buildDomFromArray($dom, $child, $item);
                    } elseif ($item !== '' && $item !== null) {
                        $child->appendChild($dom->createTextNode((string) $item));
                    }
                }
            } elseif (is_array($value)) {
                $child = $dom->createElement($key);
                $parent->appendChild($child);
                $this->buildDomFromArray($dom, $child, $value);
            } else {
                $child = $dom->createElement($key);
                $parent->appendChild($child);
                if ($value !== '' && $value !== null) {
                    $child->appendChild($dom->createTextNode((string) $value));
                }
            }
        }
    }

    /**
     * Decode an XHTML XML string back to the XmlEncoder array format.
     *
     * @return array<string, mixed>
     */
    private function decodeXhtmlToArray(string $xmlString): array
    {
        $decoded = $this->xmlEncoder->decode($xmlString, 'xml');

        if (!is_array($decoded)) {
            return [];
        }

        return $this->transformXhtmlArrayForReencoding($decoded);
    }

    /**
     * Recursively transform an XmlEncoder-decoded XHTML array so it can be re-encoded correctly.
     *
     * @param array<string, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private function transformXhtmlArrayForReencoding(array $data): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if ($key === '#text') {
                $combined    = is_array($value) ? implode('', $value) : (string) $value;
                $result['#'] = ($result['#'] ?? '') . $combined;
                continue;
            }

            if (is_array($value) && array_is_list($value)) {
                $transformed = [];
                foreach ($value as $item) {
                    if (is_scalar($item)) {
                        $transformed[] = ['#' => (string) $item];
                    } elseif (is_array($item)) {
                        $transformed[] = $this->transformXhtmlArrayForReencoding($item);
                    } else {
                        $transformed[] = $item;
                    }
                }
                $result[$key] = $transformed;
            } elseif (is_array($value)) {
                $result[$key] = $this->transformXhtmlArrayForReencoding($value);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }
}
