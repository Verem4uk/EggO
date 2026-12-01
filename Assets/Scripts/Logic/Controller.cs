using DG.Tweening;
using UnityEngine;

public class Controller : MonoBehaviour
{
    public enum ScreenState { MainMenu, RoadMap, Session, Coffee }

    [SerializeField] private Level[] Levels;
    [SerializeField] private SessionView SessionView;
    [SerializeField] private RoadMapScreen RoadMap;
    [SerializeField] private CoffeeView CoffeeView;
    [SerializeField] private CanvasGroup MainMenuView;
    [SerializeField] private ColorChanger Background;
    [SerializeField] private AudioController AudioController;
    [SerializeField] private GameObject Buttons;
    [SerializeField, Min(0)] private float menuExitDuration = 0.5f;
    [SerializeField, Min(0)] private float menuExitPause = 0.5f;
    [SerializeField, Min(0)] private float buttonsFadeDuration = 1f;

    public ScreenState CurrentScreen { get; private set; } = ScreenState.MainMenu;
    public bool IsTransitioning => Transition != null && Transition.IsActive();
    public bool IsAccountModalOpen => AccountModalOpen;

    private Sequence Transition;
    private CanvasGroup SharedButtons;
    private CanvasGroupAutoFadeWithImages MenuFade;
    private CanvasGroupAutoFadeWithImages SessionFade;
    private CanvasGroupAutoFadeWithImages CoffeeFade;
    private SessionCoordinator ActiveSession;
    private bool Configured;
    private bool Started;
    private bool AccountModalOpen;
    private bool CycleDialogPending;

#if UNITY_WEBGL && !UNITY_EDITOR
    [System.Serializable]
    [UnityEngine.Scripting.Preserve]
    private sealed class WebAccountState
    {
        public bool ready;
        public string uid;
        public int completedLevel;
        public int cycle;
    }

    private string AccountUid = "";
    private int LastAccountCompletedLevel;
    private int AccountCycle;
    private int PendingAccountLevel;
    private int RegistrationLevel;
    private int PendingStartLevel;
    private int StartRequestId;
    private int AuthorizedStartLevel;

    [System.Serializable]
    [UnityEngine.Scripting.Preserve]
    private sealed class WebLevelStart
    {
        public string uid;
        public int level;
        public int requestId;
        public bool allowed;
    }

    [UnityEngine.Scripting.Preserve]
    public void ReceiveLevelStart(string json)
    {
        var result = JsonUtility.FromJson<WebLevelStart>(json);
        if (result == null || result.requestId != StartRequestId || result.level != PendingStartLevel ||
            result.uid != AccountUid) return;
        PendingStartLevel = 0;
        if (!result.allowed || CurrentScreen != ScreenState.RoadMap) return;
        AuthorizedStartLevel = result.level;
        PendingAccountLevel = result.level;
    }
    private bool PendingCheckoutReturn;
    private bool KeyboardCaptureBeforeModal;

    [UnityEngine.Scripting.Preserve]
    public void SetAccountModalOpen(string value)
    {
        bool open = value == "1";
        if (open == AccountModalOpen) return;
        if (open)
        {
            KeyboardCaptureBeforeModal = WebGLInput.captureAllKeyboardInput;
            WebGLInput.captureAllKeyboardInput = false;
        }
        else WebGLInput.captureAllKeyboardInput = KeyboardCaptureBeforeModal;
        AccountModalOpen = open;
        if (Configured) RefreshScreenInput();
    }

    // Called by the web account bridge; no Auth credentials enter Unity.
    [UnityEngine.Scripting.Preserve]
    public void ReceiveAccountState(string json)
    {
        var state = JsonUtility.FromJson<WebAccountState>(json);
        if (state == null) return;
        bool changedUser = AccountUid != (state.uid ?? "");
        bool changedCycle = AccountCycle != state.cycle;
        AccountCycle = state.cycle;
        if (changedUser || changedCycle || !state.ready)
        {
            // Keep a registration's queued free level while Auth is loading.
            // Only an in-flight paid start belongs to the previous identity.
            if (PendingStartLevel != 0 || AuthorizedStartLevel != 0) PendingAccountLevel = 0;
            PendingStartLevel = AuthorizedStartLevel = 0;
            StartRequestId++;
        }
        AccountUid = state.uid ?? "";
        int previousLevel = LastAccountCompletedLevel;
        LastAccountCompletedLevel = Mathf.Clamp(state.completedLevel, 0, Levels.Length);
        Saver.InitLevel(LastAccountCompletedLevel);
        if (!Started) return;
        // An in-flight session must never earn progress for a different account.
        if ((changedUser || !state.ready) && ActiveSession != null)
            BackToMenu();
        else if (changedCycle && ActiveSession != null)
            ReturnToRoadMap();
        else if ((changedUser || changedCycle || previousLevel != LastAccountCompletedLevel) &&
                 CurrentScreen == ScreenState.RoadMap && RegistrationLevel == 0)
        {
            CancelTransition();
            var refresh = RoadMap.ShowSequence(Saver.GetLevel());
            refresh.Join(SharedButtons.DOFade(1f, buttonsFadeDuration));
            StartTransition(refresh, ScreenState.RoadMap);
        }
    }

    [UnityEngine.Scripting.Preserve]
    public void CancelAccountRegistration()
    {
        PendingAccountLevel = RegistrationLevel = 0;
    }

    [UnityEngine.Scripting.Preserve]
    public void CompleteAccountRegistration()
    {
        // Only a sign-in requested by a level click may resume that level.
        if (RegistrationLevel != 0 && CurrentScreen == ScreenState.RoadMap)
            PendingAccountLevel = RegistrationLevel;
    }

    [UnityEngine.Scripting.Preserve]
    public void ContinueAfterCheckout() => PendingCheckoutReturn = true;

    private void Update()
    {
        if (PendingCheckoutReturn && !AccountModalOpen && !IsTransitioning)
        {
            PendingCheckoutReturn = false;
            PendingAccountLevel = RegistrationLevel = 0;
            if (CurrentScreen == ScreenState.MainMenu) OpenRoadMap();
            else if (CurrentScreen != ScreenState.RoadMap) BackToMenu();
        }
        if (PendingAccountLevel == 0 || AccountModalOpen || IsTransitioning ||
            !WebGLBridge.IsAccountReady() || !WebGLBridge.IsSignedIn()) return;
        if (CurrentScreen != ScreenState.RoadMap)
        {
            PendingAccountLevel = RegistrationLevel = 0;
            AuthorizedStartLevel = 0;
            return;
        }
        // Wait for imported guest progress as well as Auth before consuming the click.
        if (PendingAccountLevel > Saver.GetLevel() + 1) return;
        int level = PendingAccountLevel;
        PendingAccountLevel = RegistrationLevel = 0;
        PlaySession(level);
    }
#endif

    private void Awake() => Configure();

    private void Configure()
    {
        if (Configured) return;
        if (GetComponent<WebGLButtonCursor>() == null)
            gameObject.AddComponent<WebGLButtonCursor>();
        MenuFade = MainMenuView.GetComponent<CanvasGroupAutoFadeWithImages>();
        SessionFade = SessionView.GetComponent<CanvasGroupAutoFadeWithImages>();
        CoffeeFade = CoffeeView.GetComponent<CanvasGroupAutoFadeWithImages>();
        if (MenuFade != null) MenuFade.SetManagedExternally();
        if (SessionFade != null) SessionFade.SetManagedExternally();
        if (CoffeeFade != null) CoffeeFade.SetManagedExternally();
        var roadFade = RoadMap.GetComponent<CanvasGroupAutoFadeWithImages>();
        if (roadFade != null) roadFade.SetManagedExternally();
        RoadMap.ConfigureCycleReset(RequestCycleReset);
        SharedButtons = Buttons.GetComponent<CanvasGroup>();
        if (SharedButtons == null) SharedButtons = Buttons.AddComponent<CanvasGroup>();
        Configured = true;
    }

    private void OnEnable()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        Saver.InitLevel(WebGLBridge.GetLevel());
#endif
        if (Started) BackToMenu();
    }

    private void Start()
    {
        Root.Initialize(Levels);
        Started = true;
        BackToMenu();
#if UNITY_WEBGL && !UNITY_EDITOR
        WebGLBridge.SetAccountLanguage(Root.GetLanguageIndex());
        WebGLBridge.RegisterAccountReceiver(gameObject.name);
#endif
    }

    public void OpenRoadMap()
    {
        Configure();
        if (IsTransitioning || CurrentScreen != ScreenState.MainMenu) return;
        if (MenuFade != null) MenuFade.SetInput(false);
        var sequence = DOTween.Sequence().Pause();
        sequence.Append(MainMenuView.DOFade(0f, menuExitDuration).SetEase(Ease.Linear));
        sequence.AppendCallback(() => Background.ToggleColor());
        sequence.AppendInterval(menuExitPause);
        sequence.AppendCallback(() =>
        {
            SetScreens(ScreenState.RoadMap);
            SharedButtons.alpha = 0f;
        });
        float showStart = sequence.Duration();
        sequence.Append(RoadMap.ShowSequence(Saver.GetLevel()));
        sequence.Insert(showStart, SharedButtons.DOFade(1f, buttonsFadeDuration).SetEase(Ease.Linear));
        StartTransition(sequence, ScreenState.RoadMap);
    }

    public void OpenAccount()
    {
        if (AccountModalOpen || IsTransitioning || CurrentScreen != ScreenState.RoadMap) return;
        WebGLBridge.SetAccountLanguage(Root.GetLanguageIndex());
        WebGLBridge.OpenAccount();
    }

    public void RequestCycleReset()
    {
        if (AccountModalOpen || IsTransitioning || CurrentScreen != ScreenState.RoadMap || Saver.GetLevel() != Levels.Length) return;
        WebGLBridge.SetAccountLanguage(Root.GetLanguageIndex());
        WebGLBridge.ShowCycleReset();
    }

    public void PlaySession(int levelIndex)
    {
        Configure();
        if (AccountModalOpen || IsTransitioning || CurrentScreen != ScreenState.RoadMap ||
            levelIndex < 1 || levelIndex > Levels.Length) return;
        // Entitlement (free/paid access) never substitutes for completion.
        if (levelIndex > Saver.GetLevel() + 1) return;
#if UNITY_WEBGL && !UNITY_EDITOR
        if (PendingStartLevel != 0) return;
        if (levelIndex >= 2 && (!WebGLBridge.IsAccountReady() || !WebGLBridge.IsSignedIn()))
        {
            PendingAccountLevel = RegistrationLevel = levelIndex;
            WebGLBridge.SetAccountLanguage(Root.GetLanguageIndex());
            WebGLBridge.RequestRegistration();
            return;
        }
        bool authorizedStart = AuthorizedStartLevel == levelIndex;
        AuthorizedStartLevel = 0;
        bool canPlay = authorizedStart || WebGLBridge.CanPlayLevel(levelIndex);
        if (canPlay && levelIndex >= 3 && !authorizedStart)
        {
            PendingStartLevel = levelIndex;
            WebGLBridge.BeginLevel(levelIndex, ++StartRequestId);
            return;
        }
#else
        bool canPlay = levelIndex <= Saver.MaxAvailableLevel();
#endif
        if (!canPlay)
        {
#if UNITY_WEBGL && !UNITY_EDITOR
            WebGLBridge.SetAccountLanguage(Root.GetLanguageIndex());
            WebGLBridge.ShowPayments(levelIndex);
#else
            GoToCoffeeScreen();
#endif
            return;
        }

        var level = Levels[levelIndex - 1];
        var plan = new SessionFactory(count => Random.Range(0, count)).Create(level, levelIndex);
        ReleaseSession();
        ActiveSession = new SessionCoordinator(new Session(plan),
            new SessionImages(new AddressableSessionImageLoader()),
            new UnitySessionEffects(), () => Time.time);
        SessionView.Initialize(ActiveSession, level);

        var sequence = DOTween.Sequence().Pause();
        sequence.Append(RoadMap.HideSequence());
        sequence.Join(SharedButtons.DOFade(0f, buttonsFadeDuration).SetEase(Ease.Linear));
        sequence.AppendCallback(() => SetScreens(ScreenState.Session));
        float showStart = sequence.Duration();
        if (SessionFade != null) sequence.Append(SessionFade.ShowSequence(enableInput: false));
        sequence.Insert(showStart, SharedButtons.DOFade(1f, buttonsFadeDuration).SetEase(Ease.Linear));
        StartTransition(sequence, ScreenState.Session);
        Background.ToggleColor(level.BackgroundColor);
        AudioController.HandleAudio(level.BackGroundAudio);
    }

    public void GoToCoffeeScreen()
    {
        // Preserve old serialized UnityEvent callbacks without showing donation UI.
        ReturnToRoadMap();
    }

    public void ReturnToRoadMap()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        PendingStartLevel = AuthorizedStartLevel = PendingAccountLevel = RegistrationLevel = 0;
        StartRequestId++;
#endif
        Configure();
        CancelTransition();
        ReleaseSession();
        SetScreens(ScreenState.RoadMap);
        Background.ToggleColor();
        var sequence = RoadMap.ShowSequence(Saver.GetLevel());
        sequence.Join(SharedButtons.DOFade(1f, buttonsFadeDuration).SetEase(Ease.Linear));
        StartTransition(sequence, ScreenState.RoadMap);
    }

    public void BackToMenu()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        PendingStartLevel = AuthorizedStartLevel = PendingAccountLevel = RegistrationLevel = 0;
        StartRequestId++;
#endif
        Configure();
        CancelTransition();
        ReleaseSession();
        SetScreens(ScreenState.MainMenu);
        Background.ToggleColor(Background.startColor);
        AudioController.Stop();
        if (MenuFade != null)
            StartTransition(MenuFade.ShowSequence(enableInput: false), ScreenState.MainMenu);
        else MainMenuView.alpha = 1f;
    }

    private void SetScreens(ScreenState screen)
    {
        CurrentScreen = screen;
        if (screen == ScreenState.RoadMap) AudioController.ReturnToDefault();
        MainMenuView.gameObject.SetActive(screen == ScreenState.MainMenu);
        RoadMap.gameObject.SetActive(screen == ScreenState.RoadMap);
        SessionView.gameObject.SetActive(screen == ScreenState.Session);
        CoffeeView.gameObject.SetActive(screen == ScreenState.Coffee);
        Buttons.SetActive(screen == ScreenState.RoadMap || screen == ScreenState.Session);
        SharedButtons.alpha = 0f;
        // Language and audio stay usable while the screen's content is appearing.
        SetButtonsInput(screen == ScreenState.RoadMap || screen == ScreenState.Session);
    }

    private void StartTransition(Sequence sequence, ScreenState destination)
    {
        Transition = sequence;
        sequence.SetUpdate(true).OnComplete(() =>
        {
            if (Transition != sequence) return;
            Transition = null;
            CurrentScreen = destination;
            if (destination == ScreenState.RoadMap && Saver.GetLevel() == Levels.Length)
            {
                // Do not enable a single input frame between the map animation and the dialog.
                CycleDialogPending = true;
                RefreshScreenInput();
                try
                {
                    if (WebGLBridge.ShowCycleCelebration())
                    {
#if UNITY_WEBGL && !UNITY_EDITOR
                        SetAccountModalOpen("1");
#endif
                    }
                }
                finally { CycleDialogPending = false; }
            }
            RefreshScreenInput();
        }).Play();
    }

    private void SetButtonsInput(bool enabled)
    {
        if (SharedButtons == null) return;
        SharedButtons.interactable = enabled && !AccountModalOpen;
        SharedButtons.blocksRaycasts = enabled && !AccountModalOpen;
    }

    private void RefreshScreenInput()
    {
        bool enabled = !AccountModalOpen && !CycleDialogPending && !IsTransitioning;
        if (MenuFade != null) MenuFade.SetInput(enabled && CurrentScreen == ScreenState.MainMenu);
        if (SessionFade != null) SessionFade.SetInput(enabled && CurrentScreen == ScreenState.Session);
        if (CoffeeFade != null) CoffeeFade.SetInput(enabled && CurrentScreen == ScreenState.Coffee);
        if (RoadMap != null) RoadMap.SetInput(enabled && CurrentScreen == ScreenState.RoadMap);
        SetButtonsInput(enabled && (CurrentScreen == ScreenState.RoadMap || CurrentScreen == ScreenState.Session));
    }

    private void CancelTransition()
    {
        var previous = Transition;
        Transition = null;
        previous?.Kill();
    }

    public void SwitchLanguage(int index)
    {
        Root.ChangeLanguage(index);
        WebGLBridge.SetAccountLanguage(index);
        SessionView.ChangeLanguage();
        RoadMap.UpdateTexts();
    }

    private void ReleaseSession()
    {
        SessionView.ClearSession();
        ActiveSession?.Dispose();
        ActiveSession = null;
    }

    private void OnDisable()
    {
#if UNITY_WEBGL && !UNITY_EDITOR
        if (AccountModalOpen) WebGLInput.captureAllKeyboardInput = KeyboardCaptureBeforeModal;
#endif
        AccountModalOpen = false;
        CancelTransition();
        if (!Configured) return;
        if (MenuFade != null) MenuFade.SetInput(false);
        if (SessionFade != null) SessionFade.SetInput(false);
        if (CoffeeFade != null) CoffeeFade.SetInput(false);
        if (RoadMap != null) RoadMap.SetInput(false);
        SetButtonsInput(false);
    }

    private void OnDestroy()
    {
        CancelTransition();
        ActiveSession?.Dispose();
        ActiveSession = null;
    }
}

