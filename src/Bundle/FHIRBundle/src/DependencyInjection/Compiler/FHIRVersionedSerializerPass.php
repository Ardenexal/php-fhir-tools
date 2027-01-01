<?php

declare(strict_types=1);

namespace Ardenexal\FHIRTools\Bundle\FHIRBundle\DependencyInjection\Compiler;

use Ardenexal\FHIRTools\Component\Serialization\Json\FHIRJsonEncoder;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationContextFactory;
use Ardenexal\FHIRTools\Component\Serialization\Context\FHIRSerializationDebugInfo;
use Ardenexal\FHIRTools\Component\Metadata\FHIRIGTypeRegistry;
use Ardenexal\FHIRTools\Component\Serialization\FHIRSerializationService;
use Ardenexal\FHIRTools\Component\Serialization\FHIRVersionedSerializationServiceLocator;
use Ardenexal\FHIRTools\Component\Serialization\FhirVersion;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRMetadataExtractorInterface;
use Ardenexal\FHIRTools\Component\Metadata\Type\FHIRSerializedTypeResolver;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRBackboneElementJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRComplexTypeJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRLogicalModelJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIROperationPayloadJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRPrimitiveTypeJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Json\FHIRResourceJsonNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRBackboneElementXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRComplexTypeXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRLogicalModelXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIROperationPayloadXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRPrimitiveTypeXmlNormalizer;
use Ardenexal\FHIRTools\Component\Serialization\Normalizer\Xml\FHIRResourceXmlNormalizer;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * Registers per-version FHIR serialization service stacks.
 *
 * For each supported FHIR version (R4, R4B, R5) this pass programmatically
 * creates and registers:
 *
 *   - Four normalizer service definitions (resource, complex-type, primitive, backbone)
 *     each wired to the correct FHIR version string so the base Extension FQCN is
 *     resolved at construction time without any runtime class_exists probing.
 *
 *   - A Symfony Serializer instance composed of those four normalizers for ear JSON and
 *     XML encoder.
 *
 *   - A FHIRSerializationService instance (public, ID: fhir.serialization_service.{version})
 *     wrapping the version-scoped Serializer.
 *
 * After all three version stacks are registered this pass also registers:
 *
 *   - FHIRVersionedSerializationServiceLocator (public) — holds all three services for
 *     runtime version selection.
 *
 *   - Backward-compatible aliases:
 *       fhir.serialization_service              → fhir.serialization_service.{default_version}
 *       FHIRSerializationService FQCN           → fhir.serialization_service.{default_version}
 *
 * The default version is read from the `fhir.default_version` container parameter, which
 * is set by FHIRExtension::load() from the fhir.default_version bundle configuration key.
 *
 * @author Ardenexal
 */
class FHIRVersionedSerializerPass implements CompilerPassInterface
{
    /**
     * Tag priority for operation-payload normalizers in the application serializer.
     *
     * Must beat `ObjectNormalizer` (-1000), which claims any class and would silently return an
     * empty payload. Comfortably above 0 so an application's own normalizers can still be ordered
     * either side of it deliberately.
     */
    private const int APPLICATION_NORMALIZER_PRIORITY = 100;

    public function process(ContainerBuilder $container): void
    {
        /** @var string $defaultVersion */
        $defaultVersion = $container->getParameter('fhir.default_version');
        $defaultId      = 'fhir.serialization_service.' . strtolower($defaultVersion);

        foreach (FhirVersion::cases() as $version) {
            $this->registerVersionStack($container, $version);
        }

        // Locator: holds all three versioned services for runtime version selection
        $container->register(FHIRVersionedSerializationServiceLocator::class, FHIRVersionedSerializationServiceLocator::class)
            ->setArguments([
                new Reference('fhir.serialization_service.r4'),
                new Reference('fhir.serialization_service.r4b'),
                new Reference('fhir.serialization_service.r5'),
            ])
            ->setPublic(true);

        // Backward-compat aliases — both point at the configured default version
        $container->setAlias(FHIRSerializationService::class, $defaultId)->setPublic(true);
        $container->setAlias('fhir.serialization_service', $defaultId)->setPublic(true);
    }

    /**
     * Register the normalizer stack, Serializer, and FHIRSerializationService for one version.
     */
    private function registerVersionStack(ContainerBuilder $container, FhirVersion $version): void
    {
        $v = strtolower($version->value);

        // ---- Normalizers (null normalizer/denormalizer avoids circular DI;
        //      Serializer calls setSerializer() on each via SerializerAwareInterface) ----

        $igRegistryRef = new Reference(FHIRIGTypeRegistry::class);

        // Each stack gets its own type resolver carrying its version. The shared
        // FHIRTypeResolverInterface service is registered with no version, and an unversioned
        // resolver falls back to an R4-first search across all installed versions -- so every stack
        // referencing it resolved `Patient` to the R4 class, R5 stacks included.
        $typeResolverId = "fhir.type_resolver.{$v}";
        $container->register($typeResolverId, FHIRSerializedTypeResolver::class)
            ->setArguments([
                [],
                [],
                [],
                [],
                [],
                $igRegistryRef,
                $version->value,
            ])
            ->setPublic(false);
        $typeResolverRef = new Reference($typeResolverId);

        $resourceJsonId = "fhir.normalizer.resource.json.{$v}";
        $container->register($resourceJsonId, FHIRResourceJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,             // normalizer (wired by Serializer via SerializerAwareInterface)
                null,             // denormalizer
                $version->value,  // fhirVersion
                $igRegistryRef,   // igTypeRegistry
            ])
            ->setPublic(false);

        $resourceXmlId = "fhir.normalizer.resource.xml.{$v}";
        $container->register($resourceXmlId, FHIRResourceXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $complexJsonId = "fhir.normalizer.complex_type.json.{$v}";
        $container->register($complexJsonId, FHIRComplexTypeJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $complexXmlId = "fhir.normalizer.complex_type.xml.{$v}";
        $container->register($complexXmlId, FHIRComplexTypeXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $primitiveJsonId = "fhir.normalizer.primitive.json.{$v}";
        $container->register($primitiveJsonId, FHIRPrimitiveTypeJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $primitiveXmlId = "fhir.normalizer.primitive.xml.{$v}";
        $container->register($primitiveXmlId, FHIRPrimitiveTypeXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $backboneJsonId = "fhir.normalizer.backbone.json.{$v}";
        $container->register($backboneJsonId, FHIRBackboneElementJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        // ---- Operation payloads ----
        // Generated `…Input`/`…Output` classes carry no #[FhirResource], so no other normalizer
        // here claims them. Two instances are registered per version, deliberately:
        //
        //  1. `$operationJsonId` / `$operationXmlId` join the FHIR serializer below, where the
        //     sibling normalizers handle the inner `Parameters` leg via SerializerAwareInterface.
        //  2. `…app` variants are tagged `serializer.normalizer` so the *framework* serializer —
        //     and therefore API Platform's `input:` / `output:` — can build these classes. Those
        //     are given an explicit reference to the FHIR serializer for the inner leg, because
        //     the application chain has no FHIR normalizers in it.
        //
        // Two instances rather than one because a single service in both places would need to
        // reference the serializer that contains it: a circular dependency.
        $operationJsonId = "fhir.normalizer.operation_payload.json.{$v}";
        $container->register($operationJsonId, FHIROperationPayloadJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
                null,             // inner leg handled by the siblings in this same serializer
            ])
            ->setPublic(false);

        $operationXmlId = "fhir.normalizer.operation_payload.xml.{$v}";
        $container->register($operationXmlId, FHIROperationPayloadXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
                null,
            ])
            ->setPublic(false);

        $backboneXmlId = "fhir.normalizer.backbone.xml.{$v}";
        $container->register($backboneXmlId, FHIRBackboneElementXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        // CDA logical models: XML-only serialization + a JSON guard that rejects them.
        $logicalModelJsonId = "fhir.normalizer.logical_model.json.{$v}";
        $container->register($logicalModelJsonId, FHIRLogicalModelJsonNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        $logicalModelXmlId = "fhir.normalizer.logical_model.xml.{$v}";
        $container->register($logicalModelXmlId, FHIRLogicalModelXmlNormalizer::class)
            ->setArguments([
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
                null,
                null,
                $version->value,
                $igRegistryRef,
            ])
            ->setPublic(false);

        // ---- Version-scoped Symfony Serializer ----

        $serializerId = "fhir.serializer.{$v}";
        $container->register($serializerId, Serializer::class)
            ->setArguments([
                [
                    // First: nothing else claims payload classes, and a generic normalizer reaching
                    // one produces an object with every property null, silently.
                    new Reference($operationJsonId),
                    new Reference($operationXmlId),
                    new Reference($logicalModelJsonId),
                    new Reference($resourceJsonId),
                    new Reference($resourceXmlId),
                    new Reference($complexJsonId),
                    new Reference($logicalModelXmlId),
                    new Reference($complexXmlId),
                    new Reference($primitiveJsonId),
                    new Reference($primitiveXmlId),
                    new Reference($backboneJsonId),
                    new Reference($backboneXmlId),
                ],
                [
                    new Definition(FHIRJsonEncoder::class),
                    new Definition(XmlEncoder::class),
                ],
            ])
            ->setPublic(false);

        // ---- FHIRSerializationService (public, named by version) ----

        // The type resolver is the fifth argument and was previously left to its default, which
        // constructs an unversioned resolver. The service then chose a target class R4-first while
        // its own normalizers resolved per version, so the two disagreed for R4B and R5.
        $container->register("fhir.serialization_service.{$v}", FHIRSerializationService::class)
            ->setArguments([
                new Reference($serializerId),
                new Reference(FHIRSerializationContextFactory::class),
                new Reference(FHIRSerializationDebugInfo::class),
                new Reference(FHIRMetadataExtractorInterface::class),
                $typeResolverRef,
            ])
            ->setPublic(true);

        $this->registerApplicationSerializerNormalizers($container, $version, $serializerId, $igRegistryRef, $typeResolverRef);
    }

    /**
     * Tag operation-payload normalizers into the application's own serializer.
     *
     * This is what makes API Platform work with generated operation classes:
     *
     * ```php
     * #[Post(
     *     uriTemplate: '/ValueSet/{id}/$validate-code',
     *     input:       ValueSetValidateCodeInput::class,
     *     processor:   ValueSetValidateCodeProcessor::class,
     * )]
     * ```
     *
     * API Platform delegates to the framework serializer, which has no FHIR normalizers in it. Left
     * alone it falls through to `ObjectNormalizer`, which accepts the class, finds none of its
     * constructor arguments in a `Parameters` body, and returns an object with every property null —
     * no exception, no validation error. The priority below must stay above `ObjectNormalizer`
     * (-1000) for that reason.
     *
     * All three version stacks are tagged. Each normalizer claims only payloads whose declared
     * version matches its own, so exactly one handles any given class and none can shadow another.
     */
    private function registerApplicationSerializerNormalizers(
        ContainerBuilder $container,
        FhirVersion $version,
        string $fhirSerializerId,
        Reference $igRegistryRef,
        Reference $typeResolverRef,
    ): void {
        $v = strtolower($version->value);

        foreach ([
            "fhir.normalizer.operation_payload.json.{$v}.app" => FHIROperationPayloadJsonNormalizer::class,
            "fhir.normalizer.operation_payload.xml.{$v}.app"  => FHIROperationPayloadXmlNormalizer::class,
        ] as $id => $class) {
            $container->register($id, $class)
                ->setArguments([
                    new Reference(FHIRMetadataExtractorInterface::class),
                    $typeResolverRef,
                    null,
                    null,
                    $version->value,
                    $igRegistryRef,
                    // The inner `Parameters` leg goes through the FHIR serializer, not the
                    // application one — that is the whole point of this second instance.
                    new Reference($fhirSerializerId),
                ])
                ->addTag('serializer.normalizer', ['priority' => self::APPLICATION_NORMALIZER_PRIORITY])
                ->setPublic(false);
        }

        $this->registerApplicationSubResourceNormalizers($container, $version, $igRegistryRef, $typeResolverRef);
    }

    /**
     * Tag the complex-type, primitive and backbone JSON normalizers into the application serializer.
     *
     * Operation payloads were only half the problem. An application that nests a FHIR model inside one
     * of its own classes — the common case being a generated resource carried in `DomainResource.contained`
     * — hands that subtree to the *framework* serializer, which has no FHIR normalizers in it. What
     * `ObjectNormalizer` then does to it is worse than the payload case, because two of the three failures
     * are silent:
     *
     *  - `Quantity::$value` is a `numeric-string`, and FHIR `decimal` is a JSON number. A perfectly valid
     *    `{"value": 100}` throws `NotNormalizableValueException` — the only loud one.
     *  - Every `*Primitive` wrapper (`UriPrimitive`, `CodePrimitive`, `StringPrimitive`) is constructed
     *    with `value = null`: `Coding.system`, `Coding.code`, `CodeableConcept.text` and friends all
     *    arrive as objects that have lost their contents. No exception, no warning.
     *  - Choice elements resolve to null. `MedicationIngredient::$item` is declared once but reaches the
     *    wire as `itemCodeableConcept` / `itemReference`; `ObjectNormalizer` has no `#[FhirProperty]`
     *    metadata, so it treats the JSON key as unknown and discards it.
     *
     * Only the JSON normalizers are registered. XML has no equivalent entry point here — the framework
     * serializer is reached through JSON request/response handling — and the XML pair stays scoped to the
     * FHIR serializer where `FHIRResourceXmlNormalizer` sits alongside it.
     *
     * `FHIRResourceJsonNormalizer` is deliberately NOT registered. Its `denormalizeFromJSON()` guards
     * `$resolvedType !== $type && !is_subclass_of($resolvedType, $type)`, and an application that
     * subclasses a generated resource to attach its own framework metadata inverts that relation: the
     * resolver returns the generated class while the caller asked for the subclass, which *extends* it.
     * Registering it here would make every such class throw. Leaving it out lets the application's own
     * normalizers keep building the outer object while the three below fix its FHIR internals — which is
     * the split that actually works.
     *
     * Unlike the payload normalizers above, these take no inner serializer reference. Their nested legs
     * must resolve through the *application* chain, because a mixed tree alternates between application
     * classes and FHIR ones; `SerializerAwareInterface` wires that automatically.
     *
     * Default version only. `FHIRComplexTypeJsonNormalizer::supportsDenormalization()` and its two
     * siblings match on the presence of `#[FHIRComplexType]` / `#[FHIRPrimitive]` / `#[FHIRBackboneElement]`
     * and do **not** compare `fhirVersion`, so registering all three stacks would put three normalizers in
     * one chain all claiming the same class, with order deciding the winner and the losing versions
     * resolving the wrong base Extension FQCN. The payload normalizers can be registered per version
     * precisely because their payload classes are version-scoped; these are not. Applications needing a
     * non-default version on this path should use `fhir.serialization_service.{version}` directly.
     */
    private function registerApplicationSubResourceNormalizers(
        ContainerBuilder $container,
        FhirVersion $version,
        Reference $igRegistryRef,
        Reference $typeResolverRef,
    ): void {
        /** @var string $defaultVersion */
        $defaultVersion = $container->getParameter('fhir.default_version');

        if (strtolower($version->value) !== strtolower($defaultVersion)) {
            return;
        }

        $v = strtolower($version->value);

        // Argument lists differ: only the complex-type normalizer takes a type resolver.
        $definitions = [
            "fhir.normalizer.complex_type.json.{$v}.app" => [
                FHIRComplexTypeJsonNormalizer::class,
                [
                    new Reference(FHIRMetadataExtractorInterface::class),
                    $typeResolverRef,
                    null,
                    null,
                    $version->value,
                    $igRegistryRef,
                ],
            ],
            "fhir.normalizer.primitive.json.{$v}.app" => [
                FHIRPrimitiveTypeJsonNormalizer::class,
                [
                    new Reference(FHIRMetadataExtractorInterface::class),
                    null,
                    null,
                    $version->value,
                    $igRegistryRef,
                ],
            ],
            "fhir.normalizer.backbone.json.{$v}.app" => [
                FHIRBackboneElementJsonNormalizer::class,
                [
                    new Reference(FHIRMetadataExtractorInterface::class),
                    null,
                    null,
                    $version->value,
                    $igRegistryRef,
                ],
            ],
        ];

        foreach ($definitions as $id => [$class, $arguments]) {
            $container->register($id, $class)
                ->setArguments($arguments)
                ->addTag('serializer.normalizer', ['priority' => self::APPLICATION_NORMALIZER_PRIORITY])
                ->setPublic(false);
        }
    }
}
