using Verifier.Output;

namespace Verifier.Inspection;

/// <summary>
/// Hashes the files in the archive that can run code, so the host can match them with the author's VirusTotal scans.
/// </summary>
public static class RunnableFileHasher
{
    public const int MaxFiles = 500;

    /// <summary>Archives are included, because they can hide any of the others.</summary>
    private static readonly HashSet<string> Extensions = new(StringComparer.OrdinalIgnoreCase)
    {
        ".dll", ".exe", ".msi", ".scr", ".com", ".bat", ".cmd", ".ps1", ".vbs", ".jar", ".zip", ".7z", ".rar",
    };

    /// <summary>Whether a file can run code, or holds files that can, judged by its extension.</summary>
    public static bool IsRunnable(string path)
    {
        // Windows drops dots and spaces at the end of a name, so "mod.dll." becomes a DLL on the player's computer.
        return Extensions.Contains(Path.GetExtension(path.TrimEnd('.', ' ')));
    }

    /// <summary>Hashes the given files, up to the cap.</summary>
    public static List<HashedFile> Hash(string extractDir, List<string> relativePaths)
    {
        return [.. relativePaths
            .Take(MaxFiles)
            .Select(path => new HashedFile(path, FileHasher.Sha256(Path.Combine(extractDir, path))))];
    }
}
