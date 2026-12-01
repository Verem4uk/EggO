#if UNITY_EDITOR
using System;
using System.Linq;
using System.Reflection;
using DG.Tweening;
using UnityEditor;
using UnityEditor.SceneManagement;
using UnityEngine;
using UnityEngine.UI;

public static class FreshGuestProgressAudit
{
    private const BindingFlags Private = BindingFlags.Instance | BindingFlags.NonPublic;
    public static void Run()
    {
        int previous = Saver.GetLevel();
        try
        {
            typeof(DOTween).GetField("initialized", BindingFlags.Static | BindingFlags.NonPublic).SetValue(null, true);
            var scene = EditorSceneManager.OpenScene("Assets/Scenes/MainScene.unity");
            var controller = scene.GetRootGameObjects().SelectMany(root => root.GetComponentsInChildren<Controller>(true)).Single();
            Saver.InitLevel(0);
            Require(Saver.MaxAvailableLevel() == 1, "Free access must not skip the first level.");
            typeof(Controller).GetMethod("Start", Private).Invoke(controller, null);
            Complete(controller);
            controller.OpenRoadMap();
            Complete(controller);
            var map = (RoadMapScreen)typeof(Controller).GetField("RoadMap", Private).GetValue(controller);
            Require(Saver.GetLevel() == 0, "Opening the map must not complete level 1.");
            controller.PlaySession(2);
            Require(controller.CurrentScreen == Controller.ScreenState.RoadMap &&
                typeof(Controller).GetField("ActiveSession", Private).GetValue(controller) == null,
                "A direct level 2 start must not bypass first-level completion.");
            foreach (var point in map.pointsMap)
            {
                int id = (int)typeof(PointMap).GetField("ID", Private).GetValue(point);
                var button = (Button)typeof(PointMap).GetField("ActiveEggO", Private).GetValue(point);
                var past = (Image)typeof(PointMap).GetField("PastEggO", Private).GetValue(point);
                Require(!past.gameObject.activeSelf, "Fresh guest has a completed icon at level " + id);
                Require(button.interactable == (id == 1), "Only level 1 should be selectable at first launch.");
                Debug.Log("PASS: fresh level " + id + " keeps its question icon; selectable=" + button.interactable);
            }
            Saver.InitLevel(previous);
            // Also exercise actual completed sessions through all exit routes.
            SessionExitFlowAudit.Run();
        }
        catch (Exception error)
        {
            Saver.InitLevel(previous);
            Debug.LogException(error);
            EditorApplication.Exit(1);
        }
    }
    private static void Complete(Controller controller) =>
        ((Sequence)typeof(Controller).GetField("Transition", Private).GetValue(controller))?.Complete(true);
    private static void Require(bool condition, string message)
    {
        if (!condition) throw new InvalidOperationException(message);
    }
}
#endif
