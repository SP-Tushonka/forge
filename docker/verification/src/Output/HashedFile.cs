namespace Verifier.Output;

/// <summary>A file in the extracted archive with its SHA-256 as a lowercase hex string.</summary>
public sealed record HashedFile(string Path, string Sha256);
