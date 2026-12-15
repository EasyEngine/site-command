<?php

namespace AcmePhp\Cli\Serializer;

use AcmePhp\Core\Protocol\AuthorizationChallenge;
use AcmePhp\Core\Protocol\CertificateOrder;
use AcmePhp\Ssl\DistinguishedName;
use Symfony\Component\Serializer\Normalizer\GetSetMethodNormalizer;

/**
 * Denormalizes the acme-conf JSON objects through their constructors.
 *
 * Serializer 5.4's GetSetMethodNormalizer only denormalizes classes that have a setter, and these value objects have none.
 */
class ValueObjectNormalizer extends GetSetMethodNormalizer
{
    private const CLASSES = [AuthorizationChallenge::class, CertificateOrder::class, DistinguishedName::class];

    /**
     * {@inheritdoc}
     */
    public function supportsDenormalization($data, $type, $format = null)
    {
        return \is_array($data) && \in_array($type, self::CLASSES, true);
    }
}
