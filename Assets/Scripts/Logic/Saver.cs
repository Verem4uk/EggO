using UnityEngine;

public static class Saver
{    
    public static void SetLanguage(int value)
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        WebGLBridge.SetAccountLanguage(value);
#else
        PlayerPrefs.SetInt("Language", value);
        PlayerPrefs.Save();
#endif
    }
    public static int GetLanguage()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        return WebGLBridge.GetLanguage();
#else
        return PlayerPrefs.GetInt("Language");
#endif
    }

    public static int LastPastLevel { get; private set; }

    private static int CompletedLevel;

    public static void InitLevel(int value)
    {
        CompletedLevel = Mathf.Clamp(value, 0, 7);
    }

    public static int MaxAvailableLevel() => Mathf.Min(7, GetLevel() + 1);

    public static void SetLevel(int value)
    {
        var savedIndex = GetLevel();
        if(value > savedIndex)
        {
            InitLevel(value);
        }
        LastPastLevel = value;
#if UNITY_WEBGL && !UNITY_EDITOR
        WebGLBridge.SaveLevel(value);
#endif
    }

    public static int GetLevel()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        // The web store owns guest/account completion. Local Unity preferences
        // must not make a fresh browser guest look as if a level is completed.
        return Mathf.Clamp(WebGLBridge.GetLevel(), 0, 7);
#else
        return CompletedLevel;
#endif
    }
}
