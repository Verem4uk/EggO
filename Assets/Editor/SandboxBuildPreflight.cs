#if UNITY_EDITOR
using System;
using System.IO;
using System.Linq;
using System.Text.RegularExpressions;
using UnityEditor;
using UnityEditor.AddressableAssets;
using UnityEditor.AddressableAssets.Settings;
using UnityEditor.Build;
using UnityEditor.Build.Reporting;
using UnityEngine;

// Validation only. Player/Addressables builds are started by the owner in Unity.
public sealed class SandboxBuildPreflight : IPreprocessBuildWithReport, IPostprocessBuildWithReport
{
    private const string AccountCharacterSource = "Assets/Graphics/EggOCharacter/EggO0.png";
    public int callbackOrder => -10000;

    public void OnPreprocessBuild(BuildReport report)
    {
        if (report.summary.platform == BuildTarget.WebGL) Validate();
    }

    public void OnPostprocessBuild(BuildReport report)
    {
        if (report.summary.platform != BuildTarget.WebGL) return;
        CopyHostingConfiguration(report.summary.outputPath);
    }

    public static void CopyHostingConfiguration(string outputPath)
    {
        var output = Path.GetFullPath(outputPath);
        Require(File.Exists(Path.Combine(output, "index.html")) && Directory.Exists(Path.Combine(output, "Build")), "Expected a finished Unity WebGL player directory.");
        File.Copy("Deployment/WebGL/root.htaccess", Path.Combine(output, ".htaccess"), true);
        File.Copy("Deployment/WebGL/build.htaccess", Path.Combine(output, "Build", ".htaccess"), true);
        // Keep the loader artwork together even when updating an existing build directory.
        var loaderOutput = Path.Combine(output, "loading-assets");
        Directory.CreateDirectory(loaderOutput);
        foreach (string name in new[] { "logo.png", "egg.png", "favicon.svg", "favicon.png" })
            File.Copy(Path.Combine("Assets/WebGLTemplates/EggOAccount/loading-assets", name), Path.Combine(loaderOutput, name), true);
        var coffeeOutput = Path.Combine(output, "coffee-assets");
        Directory.CreateDirectory(coffeeOutput);
        File.Copy(AccountCharacterSource, Path.Combine(coffeeOutput, "account-character.png"), true);
        var cycleOutput = Path.Combine(output, "cycle-assets");
        Directory.CreateDirectory(cycleOutput);
        File.Copy("Assets/Graphics/Elements/RESTART CYCLE BUTTON.png", Path.Combine(cycleOutput, "restart.png"), true);
        File.Copy("Assets/Graphics/EggOCharacter/level7.png", Path.Combine(cycleOutput, "level7.png"), true);
        Debug.Log("PASS: EggO hosting headers copied to the finished WebGL output. No upload performed.");
    }

    [MenuItem("Tools/EggO/Check WebGL build")]
    public static void Validate()
    {
        Require(BuildPipeline.IsBuildTargetSupported(BuildTargetGroup.WebGL, BuildTarget.WebGL), "Install Unity WebGL Build Support.");
        Require(PlayerSettings.WebGL.template == "PROJECT:EggOAccount", "Select the EggOAccount WebGL template.");
        Require(!PlayerSettings.WebGL.threadsSupport, "This Google sign-in hosting configuration requires the non-threaded WebGL player.");
        Require(File.Exists("Deployment/WebGL/root.htaccess") && File.Exists("Deployment/WebGL/build.htaccess"), "Missing EggO hosting configuration.");
        var scenes = EditorBuildSettings.scenes.Where(scene => scene.enabled).ToArray();
        Require(scenes.Length > 0 && scenes[0].path == "Assets/Scenes/MainScene.unity", "MainScene must be the first enabled build scene.");

        const string root = "Assets/WebGLTemplates/EggOAccount/";
        var html = File.ReadAllText(root + "index.html");
        var scripts = Regex.Matches(html, "<script\\s+src=\"([^\"]+)\"").Cast<Match>().Select(match => match.Groups[1].Value).ToArray();
        foreach (var script in scripts.Where(script => !script.StartsWith("https://", StringComparison.Ordinal)))
            Require(File.Exists(root + script), "Missing template script: " + script);
        int configIndex = Array.IndexOf(scripts, "build-config.js");
        Require(configIndex >= 0, "Missing build-config.js.");
        foreach (string consumer in new[] { "analytics-config.js", "analytics.js", "firebase-backend.js", "account-ui.js", "payments.js", "checkout-return.js" })
            Require(Array.IndexOf(scripts, consumer) > configIndex, "Load build-config.js before " + consumer);
        var config = File.ReadAllText(root + "build-config.js");
        var environments = Regex.Matches(config, "environment:\\s*\"(sandbox|live)\"").Cast<Match>().Select(match => match.Groups[1].Value).ToArray();
        Require(environments.Length == 2 && environments.Distinct().Count() == 1, "Payments and analytics must use the same explicit sandbox/live environment.");
        Require(Regex.Matches(config, "enabled:\\s*true").Count == 2 && config.Contains("requireConsent: false"), "Enable purchases and default-on analytics.");
        Require(File.Exists(AccountCharacterSource), "Missing registration character source: " + AccountCharacterSource);
        Require(File.Exists("Assets/Graphics/Elements/RESTART CYCLE BUTTON.png"), "Missing cycle restart icon.");
        Require(File.Exists("Assets/Graphics/EggOCharacter/level7.png"), "Missing cycle completion character.");
        foreach (string asset in new[] { "loading.css", "loading-assets/favicon.svg", "loading-assets/favicon.png", "loading-assets/logo.png", "loading-assets/egg.png", "coffee-assets/coffee0.png", "coffee-assets/coffee1.png", "account.css", "coffee-assets/sad.png", "coffee-assets/Coffee.mp3" })
            Require(File.Exists(root + asset), "Missing modal asset: " + asset);
        for (int i = 1; i <= 5; i++) Require(File.Exists(root + "coffee-assets/coffee" + i + ".png"), "Missing coffee frame " + i);
        foreach (string file in Directory.GetFiles(root, "*", SearchOption.AllDirectories))
            Require(!file.EndsWith(".php", StringComparison.OrdinalIgnoreCase) && !file.Contains("service-account"), "Private server files must not be included in WebGL: " + file);

        var settings = AddressableAssetSettingsDefaultObject.Settings;
        Require(settings != null, "Addressables settings are missing.");
        Require(settings.BuildAddressablesWithPlayerBuild == AddressableAssetSettings.PlayerBuildOption.BuildWithPlayer, "Addressables must build with the player.");
        var remoteLoad = settings.profileSettings.GetValueByName(settings.activeProfileId, "Remote.LoadPath");
        Require(remoteLoad == "https://verlema.life/EggO/Assets/WebGL", "Unexpected remote Addressables path: " + remoteLoad);
        Debug.Log("PASS: EggO sandbox build configuration, template files, scene and Addressables settings. Active target: " + EditorUserBuildSettings.activeBuildTarget + "; compression: " + PlayerSettings.WebGL.compressionFormat + ".");
        Debug.Log("Addressables output: ServerData/WebGL. Deploy its generated catalog/bundles to /EggO/Assets/WebGL together with the WebGL player.");
    }

    public static void RunBatch()
    {
        try
        {
            Validate();
            // Exercise the post-build file copy on an empty fixture, not a player build.
            var fixture = Path.Combine("Logs", "WebGLHostingCheck", Guid.NewGuid().ToString("N"));
            Directory.CreateDirectory(Path.Combine(fixture, "Build"));
            File.WriteAllText(Path.Combine(fixture, "index.html"), "<!-- Local validation fixture, not a WebGL build. -->");
            CopyHostingConfiguration(fixture);
            Require(File.ReadAllBytes(Path.Combine(fixture, "coffee-assets", "account-character.png"))
                .SequenceEqual(File.ReadAllBytes(AccountCharacterSource)), "Registration character export mismatch.");
            Require(File.ReadAllText(Path.Combine(fixture, ".htaccess")) == File.ReadAllText("Deployment/WebGL/root.htaccess"), "Root hosting copy mismatch.");
            Require(File.ReadAllText(Path.Combine(fixture, "Build", ".htaccess")) == File.ReadAllText("Deployment/WebGL/build.htaccess"), "Build hosting copy mismatch.");
            RegistrationFlowAudit.Run();
        }
        catch (Exception error) { Debug.LogException(error); EditorApplication.Exit(1); }
    }

    private static void Require(bool condition, string message)
    {
        if (!condition) throw new BuildFailedException(message);
    }
}
#endif
