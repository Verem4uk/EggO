#if UNITY_EDITOR
using System;
using System.Linq;
using System.Reflection;
using System.Threading.Tasks;
using DG.Tweening;
using UnityEditor;
using UnityEditor.SceneManagement;
using UnityEngine;
using UnityEngine.UI;

public static class SessionExitFlowAudit
{
    private const BindingFlags Private = BindingFlags.Instance | BindingFlags.NonPublic;

    public static void Run()
    {
        int originalProgress = Saver.GetLevel();
        try
        {
            if (!Application.isPlaying)
                typeof(DOTween).GetField("initialized", BindingFlags.Static | BindingFlags.NonPublic).SetValue(null, true);
            foreach (int levelNumber in new[] { 1, 3, 7 })
                foreach (string route in new[] { "next", "finish", "legacy" }) ValidateRoute(route, levelNumber);
            Saver.InitLevel(originalProgress);
            FirebaseAccountCompileCheck.Run();
        }
        catch (Exception error)
        {
            Saver.InitLevel(originalProgress);
            Debug.LogException(error);
            EditorApplication.Exit(1);
        }
    }

    private static void ValidateRoute(string route, int levelNumber)
    {
        var scene = EditorSceneManager.OpenScene("Assets/Scenes/MainScene.unity");
        var controller = scene.GetRootGameObjects().SelectMany(root => root.GetComponentsInChildren<Controller>(true)).Single();
        var view = Field<SessionView>(controller, "SessionView");
        var level = Field<Level[]>(controller, "Levels")[levelNumber - 1];
        Saver.InitLevel(levelNumber - 1);
        var session = new Session(new SessionFactory(count => 0).Create(level, levelNumber));
        var effects = new ProgressEffects();
        using (var coordinator = new SessionCoordinator(session, new SessionImages(new NoNetworkImages()), effects, () => 0))
        {
            for (int i = 0; i < 10000 && session.GetQuestion() != null; i++) session.ConfirmCurrentQuestion();
            Require(session.Result != null && session.Result.LevelCompleted, "Fixture must complete the actual level.");
            Set(view, "Coordinator", coordinator);
            Set(controller, "ActiveSession", coordinator);
            if (route == "next") view.Next();
            else if (route == "finish") view.TryFinishSession();
            else controller.GoToCoffeeScreen();

            Field<Sequence>(controller, "Transition")?.Complete(true);
            Require(controller.CurrentScreen == Controller.ScreenState.RoadMap, route + " must return to the map.");
            Require(!Field<CoffeeView>(controller, "CoffeeView").gameObject.activeSelf, route + " exposed legacy donation UI.");
            Require(Field<SessionCoordinator>(controller, "ActiveSession") == null, "Finished session was not released.");
            Require(Saver.GetLevel() == levelNumber && effects.Saves == 1, "Progress must remain saved exactly once.");
            var map = Field<RoadMapScreen>(controller, "RoadMap");
            if (levelNumber < 7)
            {
                var next = map.pointsMap.Single(point => Field<int>(point, "ID") == levelNumber + 1);
                Require(Field<Button>(next, "ActiveEggO").interactable, "Next level must be selectable after completion.");
            }
            else
            {
                var restart = Field<Button>(map, "RestartButton");
                Require(restart != null && restart.gameObject.activeSelf, "Completed cycle must expose the restart arrow.");
                foreach (var point in map.pointsMap)
                    Require(Field<Image>(point, "PastEggO").gameObject.activeSelf, "Every completed level must show its revealed image.");
                Saver.InitLevel(0);
                controller.ReturnToRoadMap();
                Field<Sequence>(controller, "Transition")?.Complete(true);
                Require(!restart.gameObject.activeSelf, "New cycle must hide the restart arrow.");
            }
            Debug.Log("PASS: level " + levelNumber + " / " + route + " exit returns to map, hides donation screen, preserves progress and unlocks next level selection.");
        }
        DOTween.KillAll();
    }

    private sealed class ProgressEffects : ISessionEffects
    {
        public int Saves;
        public void Start(int level) { }
        public void SaveProgress(int level) { Saves++; Saver.InitLevel(Math.Max(Saver.GetLevel(), level)); }
        public void Finish(int level, int duration) { }
    }
    private sealed class NoNetworkImages : ISessionImageLoader
    {
        public Task<SessionImage> LoadAsync(string key) => Task.FromException<SessionImage>(new InvalidOperationException("No image/network needed for exit routing audit."));
    }
    private static T Field<T>(object target, string name) => (T)target.GetType().GetField(name, Private).GetValue(target);
    private static void Set(object target, string name, object value) => target.GetType().GetField(name, Private).SetValue(target, value);
    private static void Require(bool condition, string message) { if (!condition) throw new InvalidOperationException(message); }
}
#endif
