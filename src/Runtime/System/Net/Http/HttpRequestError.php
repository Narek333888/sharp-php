<?php

declare(strict_types=1);

namespace SharpPhp\Runtime\System\Net\Http;

/**
 * System.Net.Http.HttpRequestError: why an HttpRequestException was thrown (ConnectionError: the server could not be
 * reached; NameResolutionError: its name is not known).
 */
enum HttpRequestError: int
{
    case Unknown = 0;
    case NameResolutionError = 1;
    case ConnectionError = 2;
    case SecureConnectionError = 3;
    case HttpProtocolError = 4;
    case ExtendedConnectNotSupported = 5;
    case VersionNegotiationError = 6;
    case UserAuthenticationError = 7;
    case ProxyTunnelError = 8;
    case InvalidResponse = 9;
    case ResponseEnded = 10;
    case ConfigurationLimitExceeded = 11;
}
