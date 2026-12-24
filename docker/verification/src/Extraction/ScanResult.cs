namespace Verifier.Extraction;

/// <summary>
/// The outcome of the post-extraction scan: the capped file tree and every file that can run code, or the limit
/// violation that was found.
/// </summary>
public sealed record ScanResult(
    List<string> FileTree,
    int SymlinksRemoved,
    bool Truncated,
    string? Error)
{
    /// <summary>Taken from the whole archive, not from the capped file tree.</summary>
    public List<string> RunnableFiles { get; init; } = [];
}
