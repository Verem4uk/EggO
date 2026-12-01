using System.Runtime.InteropServices;
using UnityEngine;

public static class WebGLBridge
{
#if UNITY_WEBGL && !UNITY_EDITOR

    [DllImport("__Internal")]
    private static extern void OpenURLInNewTab(string url);

    [DllImport("__Internal")]
    private static extern int GetEggoLevel();
    [DllImport("__Internal")]
    private static extern int GetEggoLanguage();
    [DllImport("__Internal")]
    private static extern int ShowEggoCycleCelebration();
    [DllImport("__Internal")]
    private static extern void ShowEggoCycleReset();

    [DllImport("__Internal")]
    private static extern void RegisterEggoAccountReceiver(string objectName);

    [DllImport("__Internal")]
    private static extern int IsEggoAccountReady();

    [DllImport("__Internal")]
    private static extern int IsEggoSignedIn();

    [DllImport("__Internal")]
    private static extern int CanPlayEggoLevel(int level);

    [DllImport("__Internal")]
    private static extern void BeginEggoLevel(int level, int requestId);

    [DllImport("__Internal")]
    private static extern void RequestEggoRegistration();

    [DllImport("__Internal")]
    private static extern void OpenEggoAccount();

    [DllImport("__Internal")]
    private static extern void SetEggoPointerCursor(int hand);

    [DllImport("__Internal")]
    private static extern void SaveEggoLevel(int level);

    [DllImport("__Internal")]
    private static extern void SetEggoAccountLanguage(int index);

    [DllImport("__Internal")]
    private static extern void ShowEggoPayments(int level);

    [DllImport("__Internal")]
    private static extern void ShowEggoPurchaseFeedback();

    public static void RegisterAccountReceiver(string objectName) => RegisterEggoAccountReceiver(objectName);
    public static int GetLanguage() => GetEggoLanguage();
    public static bool ShowCycleCelebration() => ShowEggoCycleCelebration() == 1;
    public static void ShowCycleReset() => ShowEggoCycleReset();
    public static bool IsAccountReady() => IsEggoAccountReady() == 1;
    public static bool IsSignedIn() => IsEggoSignedIn() == 1;
    public static bool CanPlayLevel(int level) => CanPlayEggoLevel(level) == 1;
    public static void BeginLevel(int level, int requestId) => BeginEggoLevel(level, requestId);
    public static void RequestRegistration() => RequestEggoRegistration();
    public static void OpenAccount() => OpenEggoAccount();
    public static void SetPointerCursor(bool hand) => SetEggoPointerCursor(hand ? 1 : 0);
    public static void SaveLevel(int level) => SaveEggoLevel(level);
    public static void SetAccountLanguage(int index) => SetEggoAccountLanguage(index);
    public static void ShowPayments(int level) => ShowEggoPayments(level);
    public static void ShowPurchaseFeedback() => ShowEggoPurchaseFeedback();

    public static void Open(string url)
    {
        OpenURLInNewTab(url);
    }

    public static int GetLevel()
    {
        return GetEggoLevel();
    }

#else

    public static void Open(string url)
    {
        Debug.Log("WebGLBridge.Open: " + url);
    }

    public static int GetLevel()
    {        
        return 0;
    }

    public static void RegisterAccountReceiver(string objectName) { }
    public static int GetLanguage() => Saver.GetLanguage();
    public static bool ShowCycleCelebration() => false;
    public static void ShowCycleReset() { }
    public static bool IsAccountReady() => true;
    public static bool IsSignedIn() => true;
    public static bool CanPlayLevel(int level) => level <= Saver.MaxAvailableLevel();
    public static void BeginLevel(int level, int requestId) { }
    public static void RequestRegistration() { }
    public static void OpenAccount() { }
    public static void SetPointerCursor(bool hand) { }
    public static void SaveLevel(int level) { }
    public static void SetAccountLanguage(int index) { }
    public static void ShowPayments(int level) { }
    public static void ShowPurchaseFeedback() { }

#endif
}
